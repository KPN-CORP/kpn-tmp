<?php

namespace Database\Seeders\Demo;

use App\Models\Competency;
use App\Models\CompetencyAssessment;
use App\Models\CompetencyAssessmentScore;
use App\Models\Employee;
use App\Models\MatrixGrade;
use App\Services\Facecard\CompetencyAssessmentService;
use App\Services\Facecard\MatrixGradeSettingService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Demo data for Facecard Settings -> Matrix Grade and the competency
 * assessment scored against it.
 *
 *     php artisan db:seed --class=Database\\Seeders\\Demo\\CompetencyMatrixDemoSeeder
 *
 * 1. A Matrix Grade for 2025 and 2026 for every corporate grade the employees
 *    hold. Higher grades expect more competencies at higher levels:
 *
 *      grade 1–2  5 competencies   culture first, then soft
 *      grade 3–4  9 competencies   + the rest of soft, one technical
 *      grade 5–6  11 competencies
 *      grade 7–9  every competency, at the top of its ladder for culture
 *
 *    Technical competencies sit one level below the others, so the lower
 *    tiers carry level-0 targets ("expected, nothing required yet").
 *
 * 2. A 2026 assessment for every employee, proposed at their own grade and
 *    scored against that grade's matrix. Each employee meets a set share of
 *    the competencies (MET_SHARE, cycled), so Recommended, Need Development
 *    and Not Recommended all appear. A met competency lands on its target or
 *    one above, a missed one one below. 2025 is left to TalentDemoSeeder's legacy (nine-column)
 *    assessments, so the "assessed before the Matrix Grade" view has data too.
 *
 * Built only from the competencies and ladders that exist (IdpMasterDemoSeeder
 * or real data). Idempotent and additive: a matrix grade that already exists
 * is left as it is, and an employee who already has a scored 2026 assessment
 * is skipped. A 2026 assessment still in the old nine-column shape IS
 * replaced — that is the point of the seeder.
 */
class CompetencyMatrixDemoSeeder extends Seeder
{
    private const PERIODS = [2025, 2026];

    private const ASSESSED_PERIOD = 2026;

    /** Competencies per tier (grade 1–2, 3–4, 5–6, 7–9). */
    private const TIER_SIZE = [5, 9, 11, PHP_INT_MAX];

    /** Type order: what a grade is expected to master first. */
    private const TYPE_ORDER = ['Culture', 'Soft Competency', 'Technical Competency'];

    /**
     * The share of competencies each employee meets, cycled across employees
     * — three Recommended (≥ 7/9), two Need Development (≥ 5/9), three Not
     * Recommended in every eight.
     */
    private const MET_SHARE = [1.0, 0.9, 0.8, 0.7, 0.6, 0.5, 0.35, 0.2];

    public function __construct(
        private readonly MatrixGradeSettingService $matrices,
        private readonly CompetencyAssessmentService $assessments,
    ) {}

    public function run(): void
    {
        $competencies = $this->competencies();

        if ($competencies->isEmpty()) {
            $this->command?->warn('  no competency with an active proficiency level -- run IdpMasterDemoSeeder first.');

            return;
        }

        $employees = $this->employees();

        if ($employees->isEmpty()) {
            $this->command?->warn('  no employees on kpncorp -- matrix grade demo skipped.');

            return;
        }

        $grades = $employees->pluck('job_level')->filter()->unique()->sort()->values();

        $created = $this->seedMatrices($grades, $competencies);
        [$assessed, $skipped] = $this->seedAssessments($employees);

        $this->command?->info("  matrix grades: {$created} created (".MatrixGrade::count().' total)'
            ." | {$assessed} assessments scored for ".self::ASSESSED_PERIOD
            .($skipped ? ", {$skipped} already scored" : ''));
    }

    /**
     * Active competencies with at least one active rung, in the order a grade
     * picks them up.
     *
     * @return Collection<int, Competency>
     */
    private function competencies(): Collection
    {
        return Competency::with(['competencyType', 'proficiencyLevels'])
            ->where('is_active', true)
            ->get()
            ->filter(fn (Competency $c) => $c->proficiencyLevels->contains('is_active', true))
            ->sortBy(fn (Competency $c) => [$this->typeRank($c), $c->name_en])
            ->values();
    }

    /**
     * @return Collection<int, Employee>
     */
    private function employees(): Collection
    {
        try {
            return Employee::whereNotNull('job_level')->where('job_level', '<>', '')
                ->orderBy('employee_id')
                ->get(['employee_id', 'job_level', 'group_company', 'designation_name']);
        } catch (\Throwable) {
            return collect();
        }
    }

    /**
     * @param  Collection<int, string>  $grades
     * @param  Collection<int, Competency>  $competencies
     */
    private function seedMatrices(Collection $grades, Collection $competencies): int
    {
        $created = 0;

        foreach (self::PERIODS as $period) {
            foreach ($grades as $grade) {
                if (MatrixGrade::where('period', $period)->where('grade', $grade)->exists()) {
                    continue; // never overwrite a matrix someone set up
                }

                $tier = $this->tier($grade);

                $targets = $competencies->take(self::TIER_SIZE[$tier])->map(fn (Competency $c) => [
                    'competency_id' => $c->id,
                    'target_proficiency_level_id' => $this->rungAt($c, $this->targetSequence($c, $tier)),
                ])->values()->all();

                $this->matrices->save(null, ['period' => $period, 'grade' => $grade, 'competencies' => $targets]);
                $created++;
            }
        }

        return $created;
    }

    /**
     * @param  Collection<int, Employee>  $employees
     * @return array{int, int} [scored, skipped]
     */
    private function seedAssessments(Collection $employees): array
    {
        $period = self::ASSESSED_PERIOD;

        // Already scored the new way: leave them alone.
        $scored = CompetencyAssessment::where('period', $period)
            ->whereIn('id', CompetencyAssessmentScore::select('competency_assessment_id'))
            ->pluck('employee_id')->flip();

        $assessed = 0;
        $skipped = 0;

        foreach ($employees->values() as $i => $employee) {
            if ($scored->has($employee->employee_id)) {
                $skipped++;

                continue;
            }

            $matrix = $this->assessments->matrixFor($period, $employee->job_level, $employee->group_company, $employee->designation_name);

            if ($matrix === null || $matrix->competencies->isEmpty()) {
                continue;
            }

            $matrix->loadMissing('competencies.competency.proficiencyLevels', 'competencies.targetProficiencyLevel');

            $targets = $matrix->competencies->values();
            $count = $targets->count();
            $metCount = (int) round($count * self::MET_SHARE[$i % count(self::MET_SHARE)]);

            $levels = [];
            foreach ($targets as $j => $target) {
                $competency = $target->competency;
                $top = $competency->proficiencyLevels->where('is_active', true)->max('sequence') ?? 0;
                $goal = $target->targetProficiencyLevel?->sequence ?? 0;

                // Rotate which competencies are the met ones, per employee. A
                // level-0 target can't be missed, so it always reads as met.
                $met = (($j + $i) % $count) < $metCount;
                $reached = $met ? $goal + (($i + $j) % 3 === 0 ? 1 : 0) : $goal - 1;

                $levels[$competency->id] = $this->rungAt($competency, max(0, min($top, $reached)));
            }

            $date = Carbon::create($period, 3, ($i % 27) + 1);

            $this->assessments->save(
                $employee->employee_id,
                $date,
                $employee->job_level,
                $i % 3 === 0 ? 'Yes' : 'No',
                $matrix,
                $levels,
            );
            $assessed++;
        }

        return [$assessed, $skipped];
    }

    /** 0 for grade 1–2, 1 for 3–4, 2 for 5–6, 3 for 7–9. */
    private function tier(string $grade): int
    {
        $band = (int) $grade;

        return match (true) {
            $band <= 2 => 0,
            $band <= 4 => 1,
            $band <= 6 => 2,
            default => 3,
        };
    }

    /**
     * Level expected at this tier: one per tier, technical one lower (so the
     * low tiers carry level-0 targets), the top tier at the top of the ladder.
     */
    private function targetSequence(Competency $c, int $tier): int
    {
        $top = $c->proficiencyLevels->where('is_active', true)->max('sequence') ?? 0;
        $technical = $this->typeRank($c) === 2;

        $sequence = $tier === 3 && ! $technical ? $top : $tier + 1 - ($technical ? 1 : 0);

        return max(0, min($top, $sequence));
    }

    /**
     * The active rung at this position on the ladder, as the matrix / the
     * assessment store it: 0 for level 0 (or when no active rung sits there).
     */
    private function rungAt(Competency $c, int $sequence): int
    {
        if ($sequence === 0) {
            return 0;
        }

        return $c->proficiencyLevels->where('is_active', true)->firstWhere('sequence', $sequence)?->id ?? 0;
    }

    private function typeRank(Competency $c): int
    {
        $rank = array_search($c->competencyType?->name_en, self::TYPE_ORDER, true);

        return $rank === false ? count(self::TYPE_ORDER) : $rank;
    }
}
