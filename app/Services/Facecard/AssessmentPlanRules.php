<?php

namespace App\Services\Facecard;

use App\Enums\UnitOfMeasurement;
use App\Models\Competency;
use App\Models\CompetencyAssessment;
use App\Models\CompetencyKeyBehavior;
use App\Models\CompetencyProficiencyLevel;
use App\Models\IndividualDevelopmentPlan;
use App\Models\MatrixGrade;
use App\Services\Idp\Rules\PlanMasterRules;
use Illuminate\Support\Collection;

/**
 * Every check on the IDP plans a competency assessment creates or changes —
 * shared by the assessment form (StoreCompetencyAssessmentRequest) and the IDP
 * page's edit drawer (AssessmentPlanController). Nothing here writes; see
 * {@see AssessmentPlanService} for that.
 *
 * Messages are keyed by the plan field to blame, so the form can put each one
 * under its input.
 */
class AssessmentPlanRules
{
    public function __construct(
        private readonly AssessmentPlanService $plans,
        private readonly PlanMasterRules $planRules,
    ) {}

    /**
     * Why the new plans can't be created, keyed by competency id then field.
     *
     * @param  Collection<int, array{competency: Competency, target: CompetencyProficiencyLevel}>  $needed
     * @param  array<int, array<string, mixed>>  $posted  competency id => the drawer's plan fields
     * @return array<int, array<string, string>>
     */
    public function checkNew(Collection $needed, array $posted): array
    {
        if ($needed->isEmpty()) {
            return [];
        }

        $modelIds = $this->plans->activeModelIds();
        $offered = $this->behaviorIdsByLevel($needed->pluck('target.id')->filter()->all());
        $errors = [];

        foreach ($needed as $competencyId => ['competency' => $competency, 'target' => $target]) {
            $plan = $posted[$competencyId] ?? null;

            // A new plan always names the key behaviors it develops.
            if ($plan === null || ($plan['mode'] ?? null) !== 'with') {
                $errors[$competencyId] = ['key_behavior_ids' => 'Pick the key behaviors this plan develops.'];

                continue;
            }

            if ($modelIds === []) {
                $errors[$competencyId] = ['mode' => 'There is no active development cycle to file the plan under.'];

                continue;
            }

            $problems = $this->checkBehaviors($plan, $offered[$target?->id] ?? []);

            $problems += $this->checkDetails($competency, $plan, $modelIds);

            if ($problems !== []) {
                $errors[$competencyId] = $problems;
            }
        }

        return $errors;
    }

    /**
     * Why re-planning what the assessment already created can't be saved,
     * keyed by competency id then field.
     *
     * @param  array<int, array<string, mixed>>  $replans  competency id => plan fields
     * @param  array<int, CompetencyProficiencyLevel|null>  $targets  competency id => matrix target level
     * @param  Collection<int, mixed>  $unmet  the Areas of Development, keyed by competency id
     * @return array<int, array<string, string>>
     */
    public function checkReplan(CompetencyAssessment $assessment, array $replans, array $targets, Collection $unmet): array
    {
        if ($replans === []) {
            return [];
        }

        $modelIds = $this->plans->activeModelIds();
        $byCompetency = $this->plans->plansByCompetency($assessment);
        $locked = $this->plans->settledIds($byCompetency->flatten(1)->pluck('id'));
        $competencies = Competency::with('competencyType')->whereIn('id', array_keys($replans))->get()->keyBy('id');
        $offered = $this->behaviorIdsByLevel(collect($targets)->filter()->pluck('id')->all());
        $errors = [];

        foreach ($replans as $competencyId => $plan) {
            $competency = $competencies->get($competencyId);
            if ($competency === null) {
                continue;
            }

            $mode = $plan['mode'] ?? null;
            if (! in_array($mode, ['with', 'without', 'remove'], true)) {
                $errors[$competencyId] = ['mode' => 'Choose how the plan is made.'];

                continue;
            }

            // An Area of Development keeps a plan; it can only be dropped once met.
            if ($mode === 'remove' && $unmet->has($competencyId)) {
                $errors[$competencyId] = ['mode' => 'This competency is still an Area of Development, so it needs a plan.'];

                continue;
            }

            // A plan whose result is pending or approved may not be dropped.
            $existing = $byCompetency->get(AssessmentPlanService::nameKey($competency->name_en), collect());

            // Without key behavior is no longer offered; only a competency
            // already planned that way may keep it.
            if ($mode === 'without' && ! $existing->contains(fn ($row) => $row->key_behavior_id === null)) {
                $errors[$competencyId] = ['key_behavior_ids' => 'Pick the key behaviors this plan develops.'];

                continue;
            }
            $keep = match ($mode) {
                'remove' => [],
                'without' => [0],
                default => array_map('intval', (array) ($plan['key_behavior_ids'] ?? [])),
            };
            $dropsLocked = $existing->contains(
                fn (IndividualDevelopmentPlan $row) => in_array($row->id, $locked, true)
                    && ! in_array((int) ($row->key_behavior_id ?? 0), $keep, true),
            );
            if ($dropsLocked) {
                $errors[$competencyId] = ['mode' => 'A plan of this competency already has its result submitted, so it cannot be removed.'];

                continue;
            }

            if ($mode === 'remove') {
                continue;
            }

            $problems = [];
            if ($mode === 'with') {
                // A key behavior already planned stays valid even if the target
                // level has since changed.
                $allowed = array_merge(
                    $offered[$targets[$competencyId]?->id ?? 0] ?? [],
                    $existing->pluck('key_behavior_id')->filter()->map(fn ($id) => (int) $id)->all(),
                );
                $problems = $this->checkBehaviors($plan, $allowed);
            }

            $problems += $this->checkDetails($competency, $plan, $modelIds, $existing->first());

            if ($problems !== []) {
                $errors[$competencyId] = $problems;
            }
        }

        return $errors;
    }

    /**
     * Why re-saving the assessment against `$matrix` can't go ahead: plans
     * follow the matrix, so saving removes the ones for competencies this
     * grade's matrix does not list ({@see AssessmentPlanService::outsideMatrix()})
     * — which is refused when one of them already has its result submitted.
     */
    public function checkGradeChange(?CompetencyAssessment $assessment, MatrixGrade $matrix): ?string
    {
        $outside = $this->plans->outsideMatrix($assessment, $matrix);
        $settled = $outside->whereIn('id', $this->plans->settledIds($outside->pluck('id')));

        return $settled->isEmpty() ? null
            : "Grade {$matrix->grade}'s matrix does not include "
                .$settled->pluck('competency_name')->unique()->implode(', ')
                .', and a plan for it already has its result submitted. Keep the grade.';
    }

    /**
     * Why one plan's edit (IDP page) can't be saved; empty when it can.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, string>
     */
    public function checkEdit(IndividualDevelopmentPlan $plan, array $data): array
    {
        if ($this->plans->settledIds([$plan->id]) !== []) {
            return ['plan' => 'The result of this plan has been submitted, so the plan can no longer be changed.'];
        }

        $competency = $this->plans->competencyOf($plan);
        if ($competency === null) {
            return ['plan' => 'The competency this plan develops no longer exists.'];
        }

        return $this->checkDetails($competency, $data, $this->plans->activeModelIds(), $plan);
    }

    /**
     * Why the employee's target / unit / time frame for an assessment plan
     * can't be saved; empty when it can.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, string>
     */
    public function checkEmployeeDetails(IndividualDevelopmentPlan $plan, array $data): array
    {
        if (! $plan->employeeSetsDetails()) {
            return ['plan' => 'The target of this plan is set by the assessor.'];
        }

        if ($this->plans->settledIds([$plan->id]) !== []) {
            return ['plan' => 'The result of this plan has been submitted, so the plan can no longer be changed.'];
        }

        return $this->checkTargets($data);
    }

    /**
     * Why one plan can't be removed (IDP page), or null when it can: its result
     * is settled, or it is the last plan of a competency the assessment still
     * finds short of its target — an Area of Development keeps a plan, as the
     * assessment form enforces.
     */
    public function checkDelete(IndividualDevelopmentPlan $plan): ?string
    {
        if ($this->plans->settledIds([$plan->id]) !== []) {
            return 'The result of this plan has been submitted, so the plan can no longer be removed.';
        }

        $assessment = CompetencyAssessment::with('scores.competency', 'scores.targetLevel', 'scores.achievedLevel')
            ->find($plan->competency_assessment_id);
        $key = AssessmentPlanService::nameKey($plan->competency_name);

        $score = $assessment?->scores->first(fn ($s) => AssessmentPlanService::nameKey($s->competency?->name_en) === $key);
        $unmet = $score !== null && ($score->achievedLevel?->sequence ?? 0) < ($score->targetLevel?->sequence ?? 0);
        $siblings = $this->plans->plansByCompetency($assessment)->get($key, collect())->count();

        return $unmet && $siblings <= 1
            ? 'This is the only plan for an Area of Development, so it cannot be removed. Edit it instead.'
            : null;
    }

    /**
     * The fields the assessor sets — development model (of the active cycle)
     * and program (the IDP form's own cross-master rules). The target, unit and
     * time frame are the employee's ({@see checkEmployeeDetails()}). What
     * `$current` already stores is exempt, as on the IDP form, so a
     * since-changed master never blocks an unrelated edit.
     *
     * @param  array<string, mixed>  $plan
     * @param  list<int>  $modelIds  the active package's development models
     * @return array<string, string> field => message
     */
    public function checkDetails(Competency $competency, array $plan, array $modelIds, ?IndividualDevelopmentPlan $current = null): array
    {
        $problems = [];

        $modelId = (int) ($plan['development_model_id'] ?? 0);
        if (! in_array($modelId, $modelIds, true) && $modelId !== $current?->development_model_id) {
            $problems['development_model_id'] = 'Pick a development model of the active cycle.';
        }

        if (trim((string) ($plan['development_program'] ?? '')) === '') {
            $problems['development_program'] = 'Pick a development program.';
        } elseif (! isset($problems['development_model_id'])) {
            $rule = $this->planRules->check([
                'development_model_id' => $modelId,
                'competency_type' => $competency->competencyType?->name_en,
                'competency_name' => $competency->name_en,
                'development_program' => $plan['development_program'],
            ], $current);
            if ($rule !== []) {
                $problems['development_program'] = reset($rule);
            }
        }

        return $problems;
    }

    /**
     * Target, unit and time frame.
     *
     * @param  array<string, mixed>  $plan
     * @return array<string, string>
     */
    private function checkTargets(array $plan): array
    {
        $problems = [];

        $target = $plan['target'] ?? null;
        if ($target === null || $target === '' || ! is_numeric($target) || $target < 0) {
            $problems['target'] = 'Set a target (0 or more).';
        }

        if (UnitOfMeasurement::tryFrom((string) ($plan['uom'] ?? '')) === null) {
            $problems['uom'] = 'Pick a unit.';
        }

        $start = AssessmentPlanService::date($plan['time_frame_start'] ?? null);
        $end = AssessmentPlanService::date($plan['time_frame_end'] ?? null);
        if ($start === null) {
            $problems['time_frame_start'] = 'Set the start date.';
        } elseif (filled($plan['time_frame_end'] ?? null) && ($end === null || $end->lt($start))) {
            $problems['time_frame_end'] = 'The end date must be on or after the start date.';
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $plan
     * @param  list<int>  $allowed
     * @return array<string, string>
     */
    private function checkBehaviors(array $plan, array $allowed): array
    {
        $chosen = array_map('intval', (array) ($plan['key_behavior_ids'] ?? []));

        return match (true) {
            $chosen === [] => ['key_behavior_ids' => 'Pick at least one key behavior.'],
            array_diff($chosen, $allowed) !== [] => ['key_behavior_ids' => 'Only the key behaviors of the target level can be picked.'],
            default => [],
        };
    }

    /**
     * @param  list<int>  $levelIds
     * @return array<int, list<int>> level id => its key behavior ids — one query
     */
    private function behaviorIdsByLevel(array $levelIds): array
    {
        if ($levelIds === []) {
            return [];
        }

        return CompetencyKeyBehavior::whereIn('competency_proficiency_level_id', array_unique($levelIds))
            ->get(['id', 'competency_proficiency_level_id'])
            ->groupBy('competency_proficiency_level_id')
            ->map(fn ($rows) => $rows->pluck('id')->map(fn ($id) => (int) $id)->all())
            ->all();
    }
}
