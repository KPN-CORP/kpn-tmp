<?php

namespace App\Http\Requests;

use App\Models\IndividualDevelopmentPlan;
use App\Services\Facecard\AssessmentPlanRules;
use App\Services\Facecard\AssessmentPlanService;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The details of one assessment-created plan, edited on the IDP page. Only the
 * shape is checked here; the cross-master rules run under the plan's row lock
 * ({@see AssessmentPlanRules::checkEdit()}).
 */
class UpdateAssessmentPlanRequest extends FormRequest
{
    /** An assessment-created plan, by someone who may change those. */
    public function authorize(): bool
    {
        $plan = $this->route('idp');

        return $plan instanceof IndividualDevelopmentPlan
            && $plan->isFromAssessment()
            && app(AssessmentPlanService::class)->canEdit($this->user(), $plan->employee_id);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        // The assessor picks the model and program; the target and time frame
        // are the employee's (FillAssessmentPlanDetailsRequest).
        return [
            'development_model_id' => ['required', 'integer'],
            'development_program' => ['required', 'string', 'max:1000'],
        ];
    }
}
