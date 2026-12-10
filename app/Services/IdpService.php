<?php

namespace App\Services;

use App\Enums\UnitOfMeasurement;
use App\Models\Competency;
use App\Models\CompetencyType;
use App\Models\DevelopmentModel;
use App\Models\DevelopmentModelPackage;
use App\Models\DevelopmentProgram;
use App\Models\IdpApproval;
use App\Models\IndividualDevelopmentPlan;
use App\Models\ReviewTool;
use App\Models\User;
use App\Services\Facecard\AssessmentPlanService;
use App\Services\Idp\ApprovalPresenter;
use App\Services\Idp\IdpStageService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Assembles the data the IDP "manage" screen needs: the development models, an
 * employee's plans grouped by model, the master-driven dropdown options, and
 * the competency→programs map that drives the competency cascade.
 *
 * On top of that it reports where the plan set stands in the two-stage
 * workflow — the package-wide PLANNING approval, and each program's own RESULT
 * approval — together with what the viewer may do at each: edit a plan, submit
 * the planning, file a result, or decide on one.
 */
class IdpService
{
    public function __construct(
        private readonly ApprovalChainService $chain,
        private readonly IdpStageService $stage,
        private readonly AssessmentPlanService $assessmentPlans,
    ) {}

    /**
     * @param  User|null  $viewer  the signed-in user (drives can_act)
     * @param  bool  $canManage  whether the viewer may edit / submit this IDP
     * @param  bool  $withOptions  false skips the plan form's master option lists
     *                             (programs, competencies, review tools, types) — a
     *                             PDF never renders the form, and the bulk zip would
     *                             otherwise reload the whole catalogue per employee
     */
    public function manageData(
        string $employeeId,
        ?User $viewer = null,
        bool $canManage = false,
        bool $withOptions = true,
    ): array {
        $allPlans = IndividualDevelopmentPlan::where('employee_id', $employeeId)
            ->orderByDesc('id')
            ->get();

        $plans = $allPlans->groupBy('development_model_id');

        // The screen shows the ACTIVE cycle and only the active cycle. There
        // is no picker: a plan can only be written in the current package, so
        // offering the closed ones put read-only history in the way of the work.
        // With no active package there is nothing to show, which the empty
        // state covers.
        $activePackage = DevelopmentModelPackage::active();
        $activePackageId = $activePackage?->id;

        $models = DevelopmentModel::when(
            $activePackageId,
            fn ($q) => $q->where('development_model_package_id', $activePackageId),
            fn ($q) => $q->whereRaw('1 = 0'),
        )->orderByDesc('percentage')->orderBy('name')->get();

        $activeIds = $models->pluck('id')->all();

        // Only the active cycle's plans are rendered, so a row from an earlier
        // package never leaks onto the screen.
        $allPlans = $allPlans->filter(
            fn ($p) => $models->contains('id', $p->development_model_id),
        )->values();

        // Plans a competency assessment created are changed under a permission
        // of their own, not the IDP's manage rights.
        $canEditAssessment = $allPlans->contains->isFromAssessment()
            && $this->assessmentPlans->canEdit($viewer, $employeeId);

        $workflow = $this->workflow($employeeId, $activePackage, $models, $allPlans, $viewer, $canManage, $canEditAssessment);

        $developmentModels = $models->map(fn ($m) => [
            'id' => $m->id,
            'name' => $m->name,
            'percentage' => $m->percentage,
            'description_en' => $m->description_en,
            'description_id' => $m->description_id,
            // Only a viewer who may manage the plan can add to it, and only to
            // an active-package model while the set is not frozen in review.
            'can_add' => $canManage && in_array($m->id, $activeIds, true) && $workflow['planning']['plans_editable'],
            'is_active_package' => in_array($m->id, $activeIds, true),
            'plans' => ($plans->get($m->id) ?? collect())
                ->map(fn ($p) => array_merge($p->toArray(), ['stage' => $workflow['planFlags'][$p->id]]))
                ->values(),
        ]);

        if (! $withOptions) {
            return [
                'developmentModels' => $developmentModels,
                'planning' => $workflow['planning'],
                'progress' => $workflow['progress'],
            ];
        }

        $programs = DevelopmentProgram::with('competencyType:id,name_en')
            ->orderBy('name_en')
            ->get(['id', 'name_en', 'name_id', 'development_model_id', 'competency_type_id']);

        // Only active masters are offered for new plans. Plans store the name
        // verbatim, so items already picked from a since-deactivated competency
        // / review tool keep displaying — same read-only treatment the
        // historical development models get above.
        $competencies = Competency::with([
            'competencyType:id,name_en',
            'developmentPrograms:id,name_en,name_id,development_model_id,competency_type_id',
            'developmentPrograms.competencyType:id,name_en',
        ])
            ->active()
            ->orderBy('name_en')
            ->get(['id', 'name_en', 'name_id', 'competency_type_id']);

        $reviewTools = ReviewTool::active()->orderBy('name_en')->get(['id', 'name_en', 'name_id']);

        // The competency types come from the master table rather than a
        // hard-coded pair. A plan stores the type's NAME verbatim (the column is
        // a string, not an FK), so the option value is `name_en` like every
        // other master here.
        $competencyTypes = CompetencyType::orderBy('name_en')->get(['id', 'name_en', 'name_id']);

        // Shape a master row into a localizable option. `value` is the canonical
        // name that IDP rows store and match on; value_en/value_id drive the
        // display label. `competency_type` is the master's competency type as
        // the plan stores it (a name string, not an id) — null when the master
        // is untyped, which by convention makes it global and fits every type.
        $option = fn ($m) => [
            'value' => $m->name_en,
            'value_en' => $m->name_en,
            'value_id' => $m->name_id,
            'competency_type' => $m->competencyType?->name_en,
        ];

        // A development program additionally carries the development model it is
        // filed under (the 70-20-10 split). A plan is added under one model, so
        // the picker only offers that model's programs. Null is legacy data with
        // no model, which — like an untyped master — counts as global.
        $programOption = fn (DevelopmentProgram $p) => $option($p) + ['model_id' => $p->development_model_id];

        // competency name (lower-cased) => [{ value, value_en, value_id,
        // competency_type, model_id }] — the programs that build it, so the
        // plan form can narrow the program picker to the chosen competency.
        $competencyMap = [];
        foreach ($competencies as $competency) {
            $linked = $competency->developmentPrograms
                ->map($programOption)
                ->values();

            if ($linked->isNotEmpty()) {
                $competencyMap[strtolower(trim($competency->name_en))] = $linked;
            }
        }

        return [
            'developmentModels' => $developmentModels,
            'options' => [
                // Every type — the catch-all "Others" included — picks its
                // competency from the master data, so a type carries nothing
                // beyond its name.
                'competencyTypes' => $competencyTypes->map($option)->values(),
                'competencyNames' => $competencies->map($option)->values(),
                // Deduped per model, not globally: a program name is unique
                // within a development model, so the same name may legitimately
                // exist under two models as two different programs.
                'developmentPrograms' => $programs->map($programOption)
                    ->unique(fn (array $p) => $p['model_id'].'|'.strtolower(trim((string) $p['value'])))
                    ->values(),
                'reviewTools' => $reviewTools->map($option)->values(),
                // Not master data but a fixed enum. Both languages travel
                // with it, the way a master's name does: at 55 units a second
                // copy in `Config/locales` would be a drift hazard.
                'unitsOfMeasurement' => UnitOfMeasurement::options(),
            ],
            'competencyMap' => $competencyMap,
            'planning' => $workflow['planning'],
            'progress' => $workflow['progress'],
            // What the edit drawer for an assessment-created plan picks from;
            // null when the viewer may not change those plans.
            'idpAssessmentOptions' => $canEditAssessment
                ? $this->assessmentPlans->options(array_filter(array_unique(array_column($workflow['planFlags'], 'assessment_competency_id'))))
                : null,
        ];
    }

    /**
     * Competency ids by the name key a plan stores (assessment plans name their
     * competency verbatim) — matched case-insensitively, one query.
     *
     * @param  Collection<int, string>  $names
     * @return Collection<string, int>
     */
    private function competencyIdsByName(Collection $names): Collection
    {
        $keys = $names->map(fn ($name) => AssessmentPlanService::nameKey($name))->unique()->values()->all();

        return Competency::whereIn(DB::raw('LOWER(TRIM(name_en))'), $keys ?: [''])
            ->get(['id', 'name_en'])
            ->mapWithKeys(fn (Competency $c) => [AssessmentPlanService::nameKey($c->name_en) => $c->id]);
    }

    /**
     * The two-stage state of an employee's plan set: the package-wide planning
     * approval, the per-row flags the table renders, and the headline counts the
     * stage tracker shows.
     *
     * @param  Collection<int, DevelopmentModel>  $models
     * @param  Collection<int, IndividualDevelopmentPlan>  $allPlans
     * @return array{planning: array<string, mixed>, planFlags: array<int, array<string, mixed>>, progress: array<string, int>}
     */
    private function workflow(
        string $employeeId,
        ?DevelopmentModelPackage $selectedPackage,
        Collection $models,
        Collection $allPlans,
        ?User $viewer,
        bool $canManage,
        bool $canEditAssessment = false,
    ): array {
        $viewerEmpId = $viewer?->employee_id;
        $presenter = new ApprovalPresenter;

        // modelId => packageId, so each plan can be attributed to the planning
        // approval that covers it. A plan under a previous package answers to
        // that package's own approval, not the active one.
        $packageOfModel = $models->pluck('development_model_package_id', 'id');

        $packageIds = $packageOfModel->values()
            ->merge([$selectedPackage?->id])
            ->filter()
            ->unique()
            ->values();

        // The current (latest) planning approval for every package in play.
        $planningApprovals = IdpApproval::planning()
            ->where('employee_id', $employeeId)
            ->whereIn('development_model_package_id', $packageIds->all() ?: [0])
            ->with('steps')
            ->orderBy('id')
            ->get()
            // Ascending order means the last one written wins — the latest
            // revision, which is the current approval for that package.
            ->keyBy('development_model_package_id');

        $resultApprovals = IdpApproval::result()
            ->where('employee_id', $employeeId)
            ->with('steps')
            // Ascending, so keyBy keeps the latest round of each result.
            ->orderBy('id')
            ->get()
            ->keyBy('individual_development_plan_id');

        $chainLayers = $this->chain->layersFor($employeeId);

        $presenter->prime(
            $presenter->approverIds($planningApprovals->values()->merge($resultApprovals->values()))
                ->merge($chainLayers),
        );

        $chainPreview = $presenter->preview($chainLayers);

        // competency name => id, for the assessment plans' edit drawer.
        $assessmentCompetencyIds = $canEditAssessment
            ? $this->competencyIdsByName($allPlans->filter->isFromAssessment()->pluck('competency_name'))
            : collect();

        // --- Per-plan flags -------------------------------------------------
        $planFlags = [];

        foreach ($allPlans as $plan) {
            $packageId = $packageOfModel[$plan->development_model_id] ?? null;
            $planning = $packageId !== null ? $planningApprovals->get($packageId) : null;
            $frozen = ! $this->stage->plansEditable($planning);

            $result = $resultApprovals->get($plan->id);
            $resultStatus = $result?->status;
            $settled = in_array($resultStatus, ['pending', 'approved'], true);

            // Created by a competency assessment: approved on creation and
            // locked — only its result is filed.
            $fromAssessment = $plan->isFromAssessment();

            $planFlags[$plan->id] = [
                'from_assessment' => $fromAssessment,
                'planning_approved' => $plan->isPlanningApproved(),
                'planning_approved_at' => $plan->planning_approved_at?->toDateTimeString(),
                // The planning fields are editable while the set is not in
                // flight and the result has not been settled on top of them.
                // An assessment plan sits outside the employee's set, so only
                // its own permission and its result lock apply.
                'can_edit' => $fromAssessment
                    ? $canEditAssessment && ! $settled
                    : $canManage && ! $frozen && ! $settled,
                'can_delete' => $fromAssessment
                    ? $canEditAssessment && ! $settled
                    : $canManage && ! $frozen && ! $settled,
                // The assessor picked only the model and program; the employee
                // sets the target, unit and time frame here, and files no
                // result until they have.
                'needs_details' => $plan->needsEmployeeDetails(),
                'can_fill_details' => $plan->employeeSetsDetails() && $canManage && ! $settled,
                'assessment_competency_id' => $fromAssessment
                    ? $assessmentCompetencyIds->get(AssessmentPlanService::nameKey($plan->competency_name))
                    : null,
                'frozen_by_planning' => $frozen,
                'result' => [
                    'status' => $plan->isPlanningApproved() ? ($resultStatus ?? 'open') : 'locked',
                    'filled' => $plan->isRealized(),
                    'approval' => $result ? $presenter->approval($result, $viewerEmpId) : null,
                    'chain_preview' => $result ? null : $chainPreview,
                    // The result may be filed (or re-filed after a rejection)
                    // once this row's planning is signed off.
                    'can_submit' => $canManage
                        && $plan->isPlanningApproved()
                        && ! $plan->needsEmployeeDetails()
                        && in_array($resultStatus, [null, 'rejected'], true),
                    'can_act' => $result
                        ? $presenter->approval($result, $viewerEmpId)['can_act']
                        : false,
                ],
            ];
        }

        // --- The package-wide planning stage --------------------------------
        $selectedId = $selectedPackage?->id;
        $currentPlanning = $selectedId ? $planningApprovals->get($selectedId) : null;

        $packagePlans = $selectedId
            ? $allPlans->filter(fn ($p) => ($packageOfModel[$p->development_model_id] ?? null) === $selectedId)
            : collect();

        // The planning stage is about the employee's OWN plans; the ones a
        // competency assessment created are approved already and never
        // submitted. They still count toward the result figures below.
        $ownPlans = $packagePlans->reject->isFromAssessment()->values();

        $status = $this->stage->planningStatus($currentPlanning, $ownPlans);
        $awaiting = $ownPlans->reject->isPlanningApproved()->count();

        $planning = [
            'package' => $selectedPackage ? [
                'id' => $selectedPackage->id,
                'name' => $selectedPackage->name,
                'start_date' => $selectedPackage->start_date?->toDateString(),
                'end_date' => $selectedPackage->end_date?->toDateString(),
            ] : null,
            'status' => $status,
            'approval' => $currentPlanning ? $presenter->approval($currentPlanning, $viewerEmpId) : null,
            'chain_preview' => $chainPreview,
            'history' => $this->stage
                ->planningHistory($employeeId, $selectedId, $currentPlanning?->id)
                ->map(fn (IdpApproval $a) => $presenter->approval($a, $viewerEmpId))
                ->values()
                ->all(),
            // The set may be submitted when it holds plans, is not already in
            // flight, and has something new to approve.
            'can_submit' => $canManage
                && $selectedId !== null
                && $ownPlans->isNotEmpty()
                && $status !== IdpStageService::PENDING
                && $awaiting > 0,
            'plans_editable' => $this->stage->plansEditable($currentPlanning),
            'total_plans' => $ownPlans->count(),
            'awaiting_plans' => $awaiting,
            'has_approvers' => ! empty($chainLayers),
        ];

        // --- Headline counts for the stage tracker --------------------------
        $resultStates = $packagePlans->map(fn ($p) => $planFlags[$p->id]['result']['status']);

        $progress = [
            'plans' => $packagePlans->count(),
            'planning_approved' => $packagePlans->filter->isPlanningApproved()->count(),
            'result_open' => $resultStates->filter(fn ($s) => $s === 'open')->count(),
            'result_pending' => $resultStates->filter(fn ($s) => $s === 'pending')->count(),
            'result_approved' => $resultStates->filter(fn ($s) => $s === 'approved')->count(),
            'result_rejected' => $resultStates->filter(fn ($s) => $s === 'rejected')->count(),
            'result_locked' => $resultStates->filter(fn ($s) => $s === 'locked')->count(),
        ];

        return ['planning' => $planning, 'planFlags' => $planFlags, 'progress' => $progress];
    }
}
