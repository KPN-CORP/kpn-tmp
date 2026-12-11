<?php

namespace App\Services\Facecard;

use App\Models\BusinessUnit;
use App\Models\CompetencyAssessment;
use App\Models\CompetencyAssessmentScore;
use App\Models\CompetencyProficiencyLevel;
use App\Models\Employee;
use App\Models\IndividualDevelopmentPlan;
use App\Models\MatrixGrade;
use App\Services\CorporateScopeService;
use App\Services\Idp\IdpStageService;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A competency assessment scored against the Matrix Grade of the employee's
 * proposed grade (Facecard Settings).
 *
 * The proposed grade + the assessment's year pick one matrix — the most
 * specific one for the employee's business unit and position; every competency
 * in it is scored with the level the employee reached on that competency's own
 * ladder (0 = level 0). A competency is **met** when the level reached is at
 * least the matrix's target, compared by position on the ladder.
 *
 * The verdict comes from the matrix grade's own cut-offs — counts of
 * competencies met ({@see VerdictRange}) — copied onto the assessment when it
 * is saved, like the targets, so re-setting a grade's ranges later never
 * re-labels an assessment already made.
 *
 * Shared by the profile drawer (StoreCompetencyAssessmentRequest +
 * CompetencyAssessmentController) and the Import Center's importer, so both
 * check and write the same way.
 */
class CompetencyAssessmentService
{
    public function __construct(
        private readonly IdpStageService $stage,
        private readonly CorporateScopeService $corporate,
    ) {}

    /**
     * gaps() memo: the request's checks, the plan rules and the save all ask
     * the same question about the same scores. Safe because the service is
     * bound per request (AppServiceProvider).
     *
     * @var array<string, array<int, int>>
     */
    private array $gaps = [];

    /** What {@see present()} needs loaded. */
    public const WITH = [
        'scores.competency.competencyType',
        'scores.targetLevel',
        'scores.achievedLevel',
    ];

    /**
     * The matrix an employee of this business unit and position is scored
     * against for the grade: the most specific one that applies
     * ({@see MatrixGrade::scopeApplicableTo()}), falling back to the
     * grade-wide one.
     */
    public function matrixFor(int $period, string $grade, ?string $businessUnit = null, ?string $position = null): ?MatrixGrade
    {
        return MatrixGrade::with('competencies.competency')
            ->where('period', $period)
            ->where('grade', $grade)
            ->applicableTo($businessUnit, $position)
            ->first();
    }

    /**
     * The employee's business unit and position, as matrixFor() matches them;
     * both null when kpncorp can't be read (only grade-wide matrices apply).
     *
     * @return array{0: string|null, 1: string|null}
     */
    public function scopeOf(string $employeeId): array
    {
        try {
            $employee = Employee::where('employee_id', $employeeId)->first(['group_company', 'designation_name']);
        } catch (\Throwable) {
            return [null, null];
        }

        return $this->scope($employee?->group_company, $employee?->designation_name);
    }

    /**
     * An employee's raw corporate unit + position as matrixFor() matches them.
     * The unit is folded onto the master name ("KPN Plantations" ->
     * "Plantations"), since that is what the Matrix Grade screen stores.
     *
     * @return array{0: string|null, 1: string|null}
     */
    public function scope(?string $groupCompany, ?string $position): array
    {
        $unit = filled($groupCompany)
            ? (BusinessUnit::resolveName($groupCompany, $this->corporate->businessUnits()) ?? $groupCompany)
            : null;

        return [$unit, filled($position) ? $position : null];
    }

    /**
     * Why these scores can't be saved against this matrix, keyed by competency
     * id, or `grade` / `scores` for a problem with the set as a whole. Empty
     * when they can.
     *
     * The level reached must be 0 or a rung of the competency; a rung switched
     * off can't be newly picked, but the one this employee's assessment for the
     * year already records is exempt.
     *
     * @param  array<int, int>  $scores  competency id => level id (0 = level 0)
     * @return array<int|string, string>
     */
    public function check(string $employeeId, int $period, string $grade, ?MatrixGrade $matrix, array $scores): array
    {
        if ($matrix === null) {
            return ['grade' => "Grade '{$grade}' has no matrix grade for {$period} that applies to this employee's business unit and position. Set it up in Facecard Settings -> Matrix Grade first."];
        }

        $errors = [];
        $targets = $matrix->competencies->keyBy('competency_id');

        $missing = $targets->keys()->diff(array_keys($scores));
        if ($missing->isNotEmpty()) {
            $names = $missing->map(fn ($id) => $targets[$id]->competency?->name_en ?? "#{$id}")->implode(', ');
            $errors['scores'] = "Score every competency of grade {$grade}'s matrix. Missing: {$names}.";
        }

        $stored = CompetencyAssessmentScore::whereHas(
            'assessment',
            fn ($q) => $q->where('employee_id', $employeeId)->where('period', $period),
        )->pluck('achieved_proficiency_level_id', 'competency_id');

        $levels = CompetencyProficiencyLevel::whereIn('id', array_filter($scores))->get()->keyBy('id');

        foreach ($scores as $competencyId => $levelId) {
            if (! $targets->has($competencyId)) {
                $errors[$competencyId] = "This competency is not in grade {$grade}'s matrix.";

                continue;
            }

            if ($levelId === 0) {
                continue;
            }

            $level = $levels->get($levelId);
            $name = $targets[$competencyId]->competency?->name_en;

            if ($level === null || $level->competency_id !== $competencyId) {
                $errors[$competencyId] = "That level is not a proficiency level of '{$name}'.";
            } elseif (! $level->is_active && ($stored[$competencyId] ?? null) !== $level->id) {
                $errors[$competencyId] = "'{$level->name_en}' is inactive.";
            }
        }

        return $errors;
    }

    /**
     * How far each scored matrix competency sits from its target, in rungs:
     * positive = Strength, 0 = Meet, negative = Area of Development. The one
     * place "achieved vs target" is worked out for a submission.
     *
     * @param  array<int, int>  $scores  competency id => level id (0 = level 0)
     * @return array<int, int> competency id => achieved sequence - target sequence
     */
    public function gaps(MatrixGrade $matrix, array $scores): array
    {
        $key = spl_object_id($matrix).'|'.json_encode($scores);

        return $this->gaps[$key] ??= (function () use ($matrix, $scores) {
            $matrix->loadMissing('competencies.targetProficiencyLevel');
            $reached = CompetencyProficiencyLevel::whereIn('id', array_filter($scores))->pluck('sequence', 'id');
            $gaps = [];

            foreach ($matrix->competencies as $target) {
                $levelId = $scores[$target->competency_id] ?? null;
                if ($levelId === null) {
                    continue;
                }

                $achieved = $levelId === 0 ? 0 : (int) ($reached[$levelId] ?? 0);
                $gaps[$target->competency_id] = $achieved - (int) ($target->targetProficiencyLevel?->sequence ?? 0);
            }

            return $gaps;
        })();
    }

    /**
     * Why a score's description is missing, keyed by competency id: every
     * competency reached above or below its target (Strength / Area of
     * Development) needs one. A Meet needs none.
     *
     * @param  array<int, int>  $scores  competency id => level id (0 = level 0)
     * @param  array<int, string|null>  $descriptions  competency id => text
     * @return array<int, string>
     */
    public function descriptionErrors(MatrixGrade $matrix, array $scores, array $descriptions): array
    {
        $errors = [];

        foreach ($this->gaps($matrix, $scores) as $competencyId => $gap) {
            if ($gap !== 0 && trim((string) ($descriptions[$competencyId] ?? '')) === '') {
                $errors[$competencyId] = 'Describe this competency — it is above or below its target.';
            }
        }

        return $errors;
    }

    /**
     * Create or replace this employee's assessment for the year.
     *
     * The targets are copied from the matrix as it stands now. The auto-derived
     * `matrix_grade` and the nine legacy score columns are cleared, so an old
     * assessment that is re-assessed doesn't keep a stale result beside the new
     * one.
     *
     * @param  array<int, int>  $scores  competency id => level id (0 = level 0)
     * @param  array<int, string|null>|null  $descriptions  competency id => the
     *                                                      assessor's description; null keeps the stored ones (the import).
     *                                                      A Meet never keeps one.
     */
    public function save(
        string $employeeId,
        Carbon $date,
        string $grade,
        ?string $priority,
        MatrixGrade $matrix,
        array $scores,
        ?array $descriptions = null,
    ): CompetencyAssessment {
        return DB::connection('mysql')->transaction(function () use ($employeeId, $date, $grade, $priority, $matrix, $scores, $descriptions) {
            $legacy = array_fill_keys(
                array_map(fn (string $p) => "{$p}_score", CompetencyAssessment::getCompetencyMap()),
                null,
            );

            $assessment = CompetencyAssessment::updateOrCreate(
                ['employee_id' => $employeeId, 'period' => $date->year],
                $legacy + [
                    'assessment_date' => $date,
                    'proposed_grade' => $grade,
                    'priority_for_development' => $priority,
                    'matrix_grade' => null,
                    'recommended_min' => $matrix->recommended_min,
                    'need_development_min' => $matrix->need_development_min,
                ],
            );

            $descriptions ??= $assessment->scores()->pluck('description', 'competency_id')->all();
            $gaps = $this->gaps($matrix, $scores);

            // Nothing points at a score row, so the set is simply replaced.
            $assessment->scores()->delete();

            foreach ($matrix->competencies as $target) {
                $assessment->scores()->create([
                    'competency_id' => $target->competency_id,
                    'target_proficiency_level_id' => $target->target_proficiency_level_id,
                    'achieved_proficiency_level_id' => ($scores[$target->competency_id] ?? 0) ?: null,
                    // Only a Strength or an Area of Development is described.
                    'description' => ($gaps[$target->competency_id] ?? 0) !== 0
                        && filled($descriptions[$target->competency_id] ?? null)
                        ? trim((string) $descriptions[$target->competency_id])
                        : null,
                ]);
            }

            return $assessment;
        });
    }

    /**
     * Assessments as the profile, the PDF and the bulk PDF read them.
     *
     * `$withPlans` adds, per competency, the IDP plans the assessment created
     * (the profile's form re-plans from them); the PDFs leave it off and skip
     * the queries.
     *
     * @param  Collection<int, CompetencyAssessment>  $assessments
     * @return Collection<int, array<string, mixed>>
     */
    public function presentAll(Collection $assessments, bool $withPlans = false): Collection
    {
        // Callers hand over plain collections too (a groupBy() slice, an
        // empty fallback), which can't eager-load.
        $assessments = EloquentCollection::make($assessments->all())->loadMissing(self::WITH);
        $plans = $withPlans ? $this->plansByAssessment($assessments) : [];

        return $assessments
            ->map(fn (CompetencyAssessment $a) => $this->present($a, $plans[$a->id] ?? collect()))
            ->values();
    }

    /**
     * @param  Collection<string, list<array<string, mixed>>>  $plans  competency name key => its IDP plans
     * @return array<string, mixed>
     */
    private function present(CompetencyAssessment $a, Collection $plans): array
    {
        $scores = $a->scores->map(function (CompetencyAssessmentScore $s) use ($plans) {
            $target = $s->targetLevel?->sequence ?? 0;
            $achieved = $s->achievedLevel?->sequence ?? 0;
            $own = $plans->get(AssessmentPlanService::nameKey($s->competency?->name_en), []);

            return [
                'competency_id' => $s->competency_id,
                'code' => $s->competency?->code,
                'name_en' => $s->competency?->name_en,
                'name_id' => $s->competency?->name_id,
                'competency_type' => $s->competency?->competencyType?->name_en,
                'target' => $this->level($s->targetLevel),
                'achieved' => $this->level($s->achievedLevel),
                'met' => $achieved >= $target,
                // Levels above (+) or below (-) the target.
                'gap' => $achieved - $target,
                'description' => $s->description,
                // IDP plans this assessment created for the competency.
                'planned' => count($own),
                'plans' => $own,
            ];
        })->values();

        $met = $scores->where('met', true)->count();

        return [
            'id' => $a->id,
            'period' => (int) $a->period,
            'assessment_date' => $a->assessment_date?->toDateString(),
            'proposed_grade' => $a->proposed_grade,
            'priority_for_development' => $a->priority_for_development,
            // Only on assessments made before the matrix: their auto-derived grade.
            'matrix_grade' => $a->matrix_grade,
            // Made before the matrix existed — nine legacy columns, no scores.
            'legacy' => $scores->isEmpty(),
            'scores' => $scores,
            'fit' => $scores->isEmpty() ? null : $this->fit($a, $met, $scores->count()),
        ];
    }

    /**
     * The IDP plans each assessment created, by competency — one query, plus
     * one for which are locked (result pending or approved).
     *
     * @return array<int, Collection<string, list<array<string, mixed>>>> assessment id => competency name key => plans
     */
    private function plansByAssessment(EloquentCollection $assessments): array
    {
        $rows = IndividualDevelopmentPlan::whereIn('competency_assessment_id', $assessments->modelKeys() ?: [0])
            ->orderBy('id')
            ->get();
        $locked = $this->stage->settledPlanIds($rows->modelKeys());

        return $rows
            ->groupBy('competency_assessment_id')
            ->map(fn ($plans) => $plans
                ->groupBy(fn (IndividualDevelopmentPlan $p) => AssessmentPlanService::nameKey($p->competency_name))
                ->map(fn ($group) => $group->map(fn (IndividualDevelopmentPlan $p) => [
                    'id' => $p->id,
                    'key_behavior_id' => $p->key_behavior_id,
                    'key_behavior' => $p->key_behavior,
                    'development_model_id' => $p->development_model_id,
                    'development_program' => $p->development_program,
                    'target' => $p->target,
                    'uom' => $p->uom,
                    'time_frame_start' => $p->time_frame_start?->toDateString(),
                    'time_frame_end' => $p->time_frame_end?->toDateString(),
                    'locked' => in_array($p->id, $locked, true),
                ])->values()->all()))
            ->all();
    }

    /**
     * The fit and the cut-offs it was judged by, so a reader can show the
     * bands ("0–4 Not Recommended · 5–6 Need Development · 7–9 Recommended").
     * An assessment saved before the cut-offs existed falls back to the
     * suggestion, which is what it was judged by at the time.
     *
     * @return array{met: int, total: int, status: string|null, recommended_min: int, need_development_min: int}
     */
    private function fit(CompetencyAssessment $a, int $met, int $total): array
    {
        $ranges = $a->recommended_min !== null && $a->need_development_min !== null
            ? ['recommended_min' => (int) $a->recommended_min, 'need_development_min' => (int) $a->need_development_min]
            : VerdictRange::suggest($total);

        return [
            'met' => $met,
            'total' => $total,
            'status' => VerdictRange::verdict($met, $total, $ranges['recommended_min'], $ranges['need_development_min']),
        ] + $ranges;
    }

    /**
     * @return array{id: int|null, sequence: int, code: string|null, name_en: string|null, name_id: string|null}
     */
    private function level(?CompetencyProficiencyLevel $level): array
    {
        return [
            'id' => $level?->id,
            'sequence' => $level?->sequence ?? 0,
            'code' => $level?->code,
            'name_en' => $level?->name_en,
            'name_id' => $level?->name_id,
        ];
    }
}
