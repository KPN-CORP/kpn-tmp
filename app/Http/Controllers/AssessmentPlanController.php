<?php

namespace App\Http\Controllers;

use App\Http\Requests\FillAssessmentPlanDetailsRequest;
use App\Http\Requests\UpdateAssessmentPlanRequest;
use App\Models\IndividualDevelopmentPlan;
use App\Services\Facecard\AssessmentPlanRules;
use App\Services\Facecard\AssessmentPlanService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Edit / remove an IDP plan a competency assessment created, from the IDP
 * page. Only for holders of {@see AssessmentPlanService::PERMISSION} who can
 * see the employee. The plan stays approved — the assessor set it, not the
 * employee — and its competency and key behavior stay fixed.
 *
 * Both writes lock the plan row first and decide on what is there after the
 * lock, the way every other plan write does, so a result submitted at the
 * same moment is either seen or waits.
 */
class AssessmentPlanController extends Controller
{
    public function __construct(
        private readonly AssessmentPlanService $plans,
        private readonly AssessmentPlanRules $rules,
    ) {}

    /** Authorized by the request (permission + scope). */
    public function update(UpdateAssessmentPlanRequest $request, IndividualDevelopmentPlan $idp): RedirectResponse
    {
        $this->locked($idp, function (IndividualDevelopmentPlan $plan) use ($request) {
            if ($problems = $this->rules->checkEdit($plan, $request->validated())) {
                throw ValidationException::withMessages($problems);
            }

            $this->plans->update($plan, $request->validated());
        });

        return back()->with('success', 'Development plan updated.');
    }

    /**
     * The employee fills in the target, unit and time frame of a plan the
     * assessment made without key behavior. Authorized by the request. The
     * plan stays approved: these are the employee's own numbers.
     */
    public function fillDetails(FillAssessmentPlanDetailsRequest $request, IndividualDevelopmentPlan $idp): RedirectResponse
    {
        $this->locked($idp, function (IndividualDevelopmentPlan $plan) use ($request) {
            if ($problems = $this->rules->checkEmployeeDetails($plan, $request->validated())) {
                throw ValidationException::withMessages($problems);
            }

            $this->plans->fillEmployeeDetails($plan, $request->validated());
        });

        return back()->with('success', 'Plan details saved. You can file its result now.');
    }

    public function destroy(Request $request, IndividualDevelopmentPlan $idp): RedirectResponse
    {
        abort_unless($idp->isFromAssessment(), 404);
        abort_unless($this->plans->canEdit($request->user(), $idp->employee_id), 403);

        $this->locked($idp, function (IndividualDevelopmentPlan $plan) {
            if ($blocker = $this->rules->checkDelete($plan)) {
                throw ValidationException::withMessages(['plan' => $blocker]);
            }

            $plan->delete();
        });

        return back()->with('success', 'Development plan removed from the IDP.');
    }

    /** @param  \Closure(IndividualDevelopmentPlan): void  $work */
    private function locked(IndividualDevelopmentPlan $idp, \Closure $work): void
    {
        DB::connection('mysql')->transaction(
            fn () => $work(IndividualDevelopmentPlan::whereKey($idp->id)->lockForUpdate()->firstOrFail()),
        );
    }
}
