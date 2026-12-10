<?php

namespace App\Http\Requests;

use App\Enums\UnitOfMeasurement;
use App\Models\IndividualDevelopmentPlan;
use App\Services\EmployeeScopeService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The employee's half of an assessment plan: the assessor picked the
 * development model and program, the employee sets the
 * target, unit and time frame. Whoever may manage the employee's IDP may fill
 * them in (the employee themself, layer 1, a covering admin role).
 */
class FillAssessmentPlanDetailsRequest extends FormRequest
{
    public function authorize(): bool
    {
        $plan = $this->route('idp');

        return $plan instanceof IndividualDevelopmentPlan
            && $plan->employeeSetsDetails()
            && app(EmployeeScopeService::class)->canManageIdp($this->user(), $plan->employee_id);
    }

    protected function prepareForValidation(): void
    {
        // A blank field posts as '' — make it null, so `required` reports it.
        $this->merge(collect($this->only(['target', 'uom', 'time_frame_start', 'time_frame_end']))
            ->map(fn ($v) => is_string($v) && trim($v) === '' ? null : $v)
            ->all());
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'target' => ['required', 'numeric', 'min:0', 'max:9999999999'],
            'uom' => ['required', 'string', Rule::enum(UnitOfMeasurement::class)],
            'time_frame_start' => ['required', 'date'],
            'time_frame_end' => ['nullable', 'date', 'after_or_equal:time_frame_start'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'target.required' => 'Set a target (0 or more).',
            'uom.required' => 'Pick a unit.',
            'uom.enum' => 'Pick a unit from the list.',
            'time_frame_start.required' => 'Set the start date.',
            'time_frame_end.after_or_equal' => 'The end date must be on or after the start date.',
        ];
    }
}
