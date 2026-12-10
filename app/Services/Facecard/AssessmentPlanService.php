<?php

namespace App\Services\Facecard;

use App\Enums\UnitOfMeasurement;
use App\Models\Competency;
use App\Models\CompetencyAssessment;
use App\Models\CompetencyKeyBehavior;
use App\Models\CompetencyProficiencyLevel;
use App\Models\DevelopmentModel;
use App\Models\DevelopmentModelPackage;
use App\Models\DevelopmentProgram;
use App\Models\IndividualDevelopmentPlan;
use App\Models\MatrixGrade;
use App\Models\MatrixGradeCompetency;
use App\Models\User;
use App\Services\EmployeeScopeService;
use App\Services\Idp\IdpStageService;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * IDP plans created by a competency assessment — reading and writing them.
 * Every check lives in {@see AssessmentPlanRules}.
 *
 * Every competency that comes out as an **Area of Development** (level reached
 * below the target) gets a development plan, set by the assessor in the
 * assessment drawer:
 *
 *  - **without key behavior** — one plan for the competency;
 *  - **with key behavior** — one plan per chosen key behavior of the
 *    competency's **target** level (what the employee has to reach).
 *
 * The assessor sets the development model and program, once per competency and
 * shared by its plans. The employee fills in each plan's target, unit and time
 * frame on their IDP ({@see fillEmployeeDetails()}) before filing its result. The plans are filed under
 * the **active** development-model package, approved on creation, and sit
 * outside the employee's own plan set ({@see IndividualDevelopmentPlan::scopeOwn()}):
 * never submitted, never withdrawn. The employee only files their results.
 *
 * Holders of {@see PERMISSION} may change or remove them — from the IDP page
 * (one plan) or by re-planning from the assessment form — until a plan's result
 * is pending or approved. A competency already planned by this year's
 * assessment is not planned again when the assessment is re-saved.
 *
 * Plans name their competency verbatim (like every IDP plan), so a plan is
 * matched to its competency by {@see nameKey()}; `cascadeRename` keeps the
 * names in step when a competency is renamed.
 */
class AssessmentPlanService
{
    /** Changing or removing a plan an assessment created. */
    public const PERMISSION = 'edit_assessment_idp';

    public function __construct(
        private readonly EmployeeScopeService $scope,
        private readonly IdpStageService $stage,
        private readonly CompetencyAssessmentService $assessments,
    ) {}

    /** How a plan's competency name is compared with a competency's. */
    public static function nameKey(?string $name): string
    {
        return mb_strtolower(trim((string) $name));
    }

    // --- Reads ------------------------------------------------------------------

    /**
     * What the pickers offer: the active package's development models, the
     * programs each competency can be developed by (narrowed per model on the
     * page) and the unit catalogue.
     *
     * @param  iterable<int>  $competencyIds
     * @return array<string, mixed>
     */
    public function options(iterable $competencyIds): array
    {
        $package = DevelopmentModelPackage::active();

        $models = $package
            ? DevelopmentModel::where('development_model_package_id', $package->id)
                ->orderByDesc('percentage')->orderBy('name')->get()
            : collect();

        $competencies = Competency::with([
            'competencyType:id,name_en',
            'developmentPrograms:id,name_en,name_id,development_model_id,competency_type_id',
            'developmentPrograms.competencyType:id,name_en',
        ])->whereIn('id', collect($competencyIds)->unique()->values())->get();

        $catalogue = null; // all programs, read only if some competency has no links

        $programs = [];
        foreach ($competencies as $competency) {
            $type = $competency->competencyType?->name_en;
            $linked = $competency->developmentPrograms;

            // The IDP form's rule: a competency with no linked programs is
            // global — the whole catalogue (of a fitting type) is on offer.
            if ($linked->isEmpty()) {
                $catalogue ??= DevelopmentProgram::with('competencyType:id,name_en')
                    ->get(['id', 'name_en', 'name_id', 'development_model_id', 'competency_type_id']);
                $linked = $catalogue;
            }

            $programs[$competency->id] = $linked
                ->filter(fn (DevelopmentProgram $p) => $this->fitsType($p->competencyType?->name_en, $type))
                ->map(fn (DevelopmentProgram $p) => [
                    'value' => $p->name_en,
                    'value_en' => $p->name_en,
                    'value_id' => $p->name_id,
                    'model_id' => $p->development_model_id,
                ])
                ->unique(fn (array $p) => $p['model_id'].'|'.self::nameKey($p['value']))
                ->sortBy('value')
                ->values()
                ->all();
        }

        return [
            'package' => $package ? ['id' => $package->id, 'name' => $package->name] : null,
            'models' => $models->map(fn (DevelopmentModel $m) => [
                'id' => $m->id,
                'name' => $m->name,
                'name_en' => $m->name_en ?? $m->name,
                'name_id' => $m->name_id,
                'percentage' => $m->percentage,
            ])->values()->all(),
            'programs' => (object) $programs,
            'unitsOfMeasurement' => UnitOfMeasurement::options(),
        ];
    }

    /** @return list<int> the active package's development models */
    public function activeModelIds(): array
    {
        $package = DevelopmentModelPackage::active();

        return $package
            ? DevelopmentModel::where('development_model_package_id', $package->id)->pluck('id')->all()
            : [];
    }

    /**
     * Who may change or remove an assessment-created plan: a holder of the
     * permission who can see the employee. Seeing ≠ editing, so the permission
     * is required on top of the visibility rule.
     */
    public function canEdit(?User $user, string $employeeId): bool
    {
        return $user !== null
            && $user->can(self::PERMISSION)
            && $this->scope->canView($user, $employeeId);
    }

    /**
     * The plans an assessment created, grouped by {@see nameKey()} of their
     * competency — one query.
     *
     * @return Collection<string, EloquentCollection<int, IndividualDevelopmentPlan>>
     */
    public function plansByCompetency(?CompetencyAssessment $assessment, bool $lock = false): Collection
    {
        if ($assessment === null) {
            return collect();
        }

        return IndividualDevelopmentPlan::where('competency_assessment_id', $assessment->id)
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->orderBy('id')
            ->get()
            ->groupBy(fn (IndividualDevelopmentPlan $p) => self::nameKey($p->competency_name));
    }

    /**
     * @param  iterable<int>  $planIds
     * @return list<int> the plans whose result is pending or approved
     */
    public function settledIds(iterable $planIds): array
    {
        return $this->stage->settledPlanIds($planIds);
    }

    /** The competency an assessment plan develops. */
    public function competencyOf(IndividualDevelopmentPlan $plan): ?Competency
    {
        return Competency::with('competencyType')
            ->whereRaw('LOWER(TRIM(name_en)) = ?', [self::nameKey($plan->competency_name)])
            ->first();
    }

    /**
     * The plans an assessment created for competencies `$matrix` does not list
     * — what re-saving it against that grade removes.
     *
     * @return Collection<int, IndividualDevelopmentPlan>
     */
    public function outsideMatrix(?CompetencyAssessment $assessment, MatrixGrade $matrix, bool $lock = false): Collection
    {
        $matrix->loadMissing('competencies.competency');
        $inMatrix = $matrix->competencies->map(fn ($t) => self::nameKey($t->competency?->name_en))->all();

        return $this->plansByCompetency($assessment, $lock)
            ->reject(fn ($plans, $key) => in_array($key, $inMatrix, true))
            ->flatten(1)
            ->values();
    }

    /**
     * The matrix targets the scores fall short of — the Areas of Development.
     *
     * @param  array<int, int>  $scores  competency id => level id reached (0 = level 0)
     * @return Collection<int, MatrixGradeCompetency> keyed by competency id
     */
    public function unmet(MatrixGrade $matrix, array $scores): Collection
    {
        $matrix->loadMissing('competencies.competency.competencyType', 'competencies.targetProficiencyLevel');
        $reached = CompetencyProficiencyLevel::whereIn('id', array_filter($scores))->pluck('sequence', 'id');

        return $matrix->competencies
            ->filter(function (MatrixGradeCompetency $target) use ($scores, $reached) {
                $goal = $target->targetProficiencyLevel?->sequence ?? 0;
                $levelId = $scores[$target->competency_id] ?? 0;
                $achieved = $levelId ? (int) ($reached[$levelId] ?? 0) : 0;

                return $achieved < $goal;
            })
            ->keyBy('competency_id');
    }

    /**
     * The competencies that need a plan now: an Area of Development that this
     * year's assessment has not planned yet. Keyed by competency id.
     *
     * @param  array<int, int>  $scores
     * @return Collection<int, array{competency: Competency, target: CompetencyProficiencyLevel}>
     */
    public function needingPlans(MatrixGrade $matrix, array $scores, ?CompetencyAssessment $existing): Collection
    {
        $planned = $this->plansByCompetency($existing);

        return $this->unmet($matrix, $scores)
            ->reject(fn (MatrixGradeCompetency $target) => $planned->has(self::nameKey($target->competency?->name_en)))
            ->map(fn (MatrixGradeCompetency $target) => [
                'competency' => $target->competency,
                'target' => $target->targetProficiencyLevel,
            ]);
    }

    // --- Writes -----------------------------------------------------------------

    /**
     * Save the assessment and its plans in one transaction: new plans for the
     * Areas of Development not yet planned, re-planning for the ones the form
     * edits. Call after {@see AssessmentPlanRules} passed.
     *
     * This year's assessment is locked FIRST — a locking read takes no
     * snapshot — so everything read after it sees what a concurrent save of
     * the same assessment committed. Which competencies need a plan is worked
     * out again under that lock, so a double submit cannot plan one twice.
     * Two saves creating the same NEW assessment collide on its unique index
     * instead, which the caller reports.
     *
     * @param  array<int, int>  $scores  competency id => level id reached
     * @param  array<int, array<string, mixed>>  $newPlans  competency id => plan fields (validated)
     * @param  array<int, array<string, mixed>>  $replans  competency id => plan fields (validated)
     * @param  array<int, string|null>  $descriptions  competency id => the assessor's description
     * @return array{created: int, updated: int, removed: int}
     */
    public function saveWithPlans(
        string $employeeId,
        Carbon $date,
        string $grade,
        ?string $priority,
        MatrixGrade $matrix,
        array $scores,
        array $newPlans,
        array $replans,
        array $descriptions = [],
    ): array {
        return DB::connection('mysql')->transaction(function () use ($employeeId, $date, $grade, $priority, $matrix, $scores, $newPlans, $replans, $descriptions) {
            $existing = CompetencyAssessment::where('employee_id', $employeeId)
                ->where('period', $date->year)
                ->lockForUpdate()
                ->first();

            $needed = $this->needingPlans($matrix, $scores, $existing);

            // Validation saw a different state: a competency now needs a plan
            // the form did not send (another save removed its plans meanwhile).
            if ($needed->keys()->diff(array_keys($newPlans))->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'scores' => 'This assessment was changed while you were editing it. Close the form, reload and try again.',
                ]);
            }

            // Plans follow the matrix: a grade that no longer lists a competency
            // takes its plans out of the IDP (a settled one is refused by
            // AssessmentPlanRules::checkGradeChange, and kept here regardless).
            $outside = $this->outsideMatrix($existing, $matrix, lock: true);
            $settled = $this->settledIds($outside->pluck('id'));
            $dropped = $outside->reject(fn ($plan) => in_array($plan->id, $settled, true))->each->delete()->count();

            $assessment = $this->assessments->save($employeeId, $date, $grade, $priority, $matrix, $scores, $descriptions);

            $created = $this->create($assessment, $needed, $newPlans);
            $changed = $this->replan($assessment, $replans);

            return [
                'created' => $created + $changed['created'],
                'updated' => $changed['updated'],
                'removed' => $changed['removed'] + $dropped,
            ];
        });
    }

    /**
     * Create the plans for the competencies that need one — approved on
     * creation. A plan the form sent for a competency no longer needing one
     * (a concurrent save planned it) is skipped.
     *
     * @param  Collection<int, array{competency: Competency, target: CompetencyProficiencyLevel}>  $needed
     * @param  array<int, array<string, mixed>>  $plans
     * @return int the number of plans created
     */
    public function create(CompetencyAssessment $assessment, Collection $needed, array $plans): int
    {
        $created = 0;

        foreach ($needed as $competencyId => ['competency' => $competency, 'target' => $target]) {
            $plan = $plans[$competencyId];

            $behaviors = $plan['mode'] === 'with'
                ? CompetencyKeyBehavior::where('competency_proficiency_level_id', $target->id)
                    ->whereIn('id', array_map('intval', (array) $plan['key_behavior_ids']))
                    ->orderBy('sequence')->orderBy('id')->get()
                : collect([null]);

            foreach ($behaviors as $behavior) {
                $this->createPlan($assessment, $competency, $behavior, $plan);
                $created++;
            }
        }

        return $created;
    }

    /**
     * Re-plan Areas of Development the assessment already planned. Per
     * competency: `remove` drops its plans; `without` keeps one plan for the
     * competency; `with` keeps one plan per chosen key behavior. Kept plans get
     * the new details in place, so their ids — and any result — survive.
     *
     * The plan rows are locked before it is decided which are settled, so a
     * result submitted meanwhile is either seen (the plan kept as it is) or
     * waits for this save. A settled plan is never changed or dropped here;
     * {@see AssessmentPlanRules::checkReplan()} refuses a re-plan that would.
     *
     * @param  array<int, array<string, mixed>>  $replans  competency id => plan fields
     * @return array{created: int, updated: int, removed: int}
     */
    public function replan(CompetencyAssessment $assessment, array $replans): array
    {
        $tally = ['created' => 0, 'updated' => 0, 'removed' => 0];
        if ($replans === []) {
            return $tally;
        }

        $byCompetency = $this->plansByCompetency($assessment, lock: true);
        $locked = $this->settledIds($byCompetency->flatten(1)->pluck('id'));
        $competencies = Competency::with('competencyType')->whereIn('id', array_keys($replans))->get()->keyBy('id');
        $behaviors = CompetencyKeyBehavior::whereIn('id', collect($replans)->flatMap(fn ($p) => (array) ($p['key_behavior_ids'] ?? [])))
            ->get()->keyBy('id');

        foreach ($replans as $competencyId => $plan) {
            $competency = $competencies->get($competencyId);
            if ($competency === null) {
                continue;
            }

            // Slot per plan: its key behavior, 0 for the plan without one.
            $wanted = match ($plan['mode']) {
                'remove' => [],
                'without' => [0 => null],
                default => collect((array) $plan['key_behavior_ids'])
                    ->map(fn ($id) => $behaviors->get((int) $id))->filter()->keyBy('id')->all(),
            };

            foreach ($byCompetency->get(self::nameKey($competency->name_en), collect()) as $row) {
                $slot = (int) ($row->key_behavior_id ?? 0);
                $isLocked = in_array($row->id, $locked, true);

                if (array_key_exists($slot, $wanted)) {
                    unset($wanted[$slot]);
                    if (! $isLocked) {
                        $row->update($this->detailAttributes($plan));
                        $tally['updated']++;
                    }
                } elseif (! $isLocked) {
                    $row->delete();
                    $tally['removed']++;
                }
            }

            foreach ($wanted as $behavior) {
                $this->createPlan($assessment, $competency, $behavior, $plan);
                $tally['created']++;
            }
        }

        return $tally;
    }

    /** Save one plan's details. Its competency and key behavior stay fixed. */
    public function update(IndividualDevelopmentPlan $plan, array $data): void
    {
        $plan->update($this->detailAttributes($data));
    }

    /** The employee's target, unit and time frame for an assessment plan. */
    public function fillEmployeeDetails(IndividualDevelopmentPlan $plan, array $data): void
    {
        $plan->update($this->targetAttributes($data));
    }

    // --- Internals --------------------------------------------------------------

    /**
     * The columns the assessor writes: model and program only. The target,
     * unit and time frame are the employee's, so a re-plan never overwrites
     * them.
     *
     * @return array<string, mixed>
     */
    private function detailAttributes(array $plan): array
    {
        return [
            'development_model_id' => (int) $plan['development_model_id'],
            'development_program' => trim((string) $plan['development_program']),
        ];
    }

    /** @return array<string, mixed> */
    private function targetAttributes(array $plan): array
    {
        return [
            'target' => (float) $plan['target'],
            'uom' => $plan['uom'],
            'time_frame_start' => self::date($plan['time_frame_start']),
            'time_frame_end' => self::date($plan['time_frame_end'] ?? null),
        ];
    }

    private function createPlan(CompetencyAssessment $assessment, Competency $competency, ?CompetencyKeyBehavior $behavior, array $plan): IndividualDevelopmentPlan
    {
        return IndividualDevelopmentPlan::create($this->detailAttributes($plan) + [
            'employee_id' => $assessment->employee_id,
            'competency_assessment_id' => $assessment->id,
            // Names stored verbatim, as every IDP plan does.
            'competency_type' => $competency->competencyType?->name_en,
            'competency_name' => $competency->name_en,
            'key_behavior_id' => $behavior?->id,
            'key_behavior' => $behavior?->name_en,
            // Approved on creation: the assessor set it.
            'planning_approved_at' => now(),
        ]);
    }

    private function fitsType(?string $programType, ?string $competencyType): bool
    {
        return $programType === null || trim($programType) === ''
            || strcasecmp(trim($programType), trim((string) $competencyType)) === 0;
    }

    /** A posted date as a day, or null when blank or unreadable. */
    public static function date(mixed $value): ?Carbon
    {
        if (blank($value)) {
            return null;
        }

        try {
            return Carbon::parse((string) $value)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }
}
