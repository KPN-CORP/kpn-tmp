<?php

namespace App\Http\Requests;

use App\Models\CompetencyAssessment;
use App\Models\CompetencyProficiencyLevel;
use App\Models\MatrixGrade;
use App\Services\EmployeeScopeService;
use App\Services\Facecard\AssessmentPlanRules;
use App\Services\Facecard\AssessmentPlanService;
use App\Services\Facecard\CompetencyAssessmentService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Validator;

/**
 * A competency assessment, scored against the Matrix Grade of the proposed
 * grade for the assessment's year: one `scores` row per competency in that
 * matrix, each the level reached (0 = level 0, else a rung id). The checks
 * against the matrix live in {@see CompetencyAssessmentService::check()},
 * which the Import Center runs too.
 *
 * A competency that comes out as an Area of Development also carries a `plan`
 * — the IDP plan(s) the assessment creates for it, with or without key
 * behaviors — or, with the edit permission, re-plans the ones it already
 * created (`plan.replan`). Which competencies need a plan is decided here, from
 * the levels posted, not trusted from the form; the checks themselves are
 * {@see AssessmentPlanRules}.
 */
class StoreCompetencyAssessmentRequest extends FormRequest
{
    private ?MatrixGrade $matrix = null;

    public function authorize(): bool
    {
        $user = $this->user();

        // Checked before validation, so nothing about an employee the user
        // cannot see is ever reported back.
        return $user !== null
            && $user->can('input_competency_assessment')
            && app(EmployeeScopeService::class)->canView($user, (string) $this->input('employee_id'));
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'employee_id' => ['required', 'string'],
            'assessment_date' => ['required', 'date', 'before_or_equal:today'],
            'proposed_grade' => ['required', 'string', 'max:25'],
            'priority_for_development' => ['required', 'string', 'in:Yes,No'],
            'scores' => ['required', 'array', 'min:1'],
            'scores.*.competency_id' => ['required', 'integer', 'distinct'],
            'scores.*.achieved_level_id' => ['required', 'integer', 'min:0'],
            // Required on a Strength / Area of Development row — decided in
            // the after-hook, which knows the targets.
            'scores.*.description' => ['nullable', 'string', 'max:2000'],
            // The IDP plan for an Area of Development; whether one is required
            // is decided in the after-hook (AssessmentPlanService).
            'scores.*.plan' => ['nullable', 'array'],
            // `without` survives only for re-planning a competency already
            // planned that way (AssessmentPlanRules::checkReplan).
            'scores.*.plan.mode' => ['nullable', 'string', 'in:with,without,remove'],
            // Set when the form edits plans this assessment already created
            // (needs AssessmentPlanService::PERMISSION).
            'scores.*.plan.replan' => ['nullable', 'boolean'],
            'scores.*.plan.key_behavior_ids' => ['nullable', 'array'],
            'scores.*.plan.key_behavior_ids.*' => ['integer'],
            'scores.*.plan.development_model_id' => ['nullable', 'integer'],
            'scores.*.plan.development_program' => ['nullable', 'string', 'max:1000'],
            'scores.*.plan.target' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'scores.*.plan.uom' => ['nullable', 'string', 'max:50'],
            'scores.*.plan.time_frame_start' => ['nullable', 'date'],
            'scores.*.plan.time_frame_end' => ['nullable', 'date'],
        ];
    }

    public function messages(): array
    {
        return [
            'proposed_grade.required' => 'Pick the proposed grade — its matrix is what the employee is assessed against.',
            'scores.required' => 'Score the competencies of the proposed grade.',
            'scores.*.achieved_level_id.required' => 'Pick the level reached.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $service = app(CompetencyAssessmentService::class);
            $period = $this->assessmentDate()->year;
            $grade = (string) $this->input('proposed_grade');
            [$businessUnit, $position] = $service->scopeOf((string) $this->input('employee_id'));
            $this->matrix = $service->matrixFor($period, $grade, $businessUnit, $position);

            $errors = $service->check((string) $this->input('employee_id'), $period, $grade, $this->matrix, $this->scores());

            // Per-competency problems land on that competency's row in the form.
            $rowOf = collect($this->input('scores'))
                ->mapWithKeys(fn ($row, $i) => [(int) $row['competency_id'] => $i]);

            foreach ($errors as $key => $message) {
                $field = match (true) {
                    $key === 'grade' => 'proposed_grade',
                    $key === 'scores' => 'scores',
                    default => "scores.{$rowOf[$key]}.achieved_level_id",
                };

                $validator->errors()->add($field, $message);
            }

            if ($errors !== []) {
                return;
            }

            foreach ($service->descriptionErrors($this->matrix, $this->scores(), $this->descriptions()) as $competencyId => $message) {
                $validator->errors()->add("scores.{$rowOf[$competencyId]}.description", $message);
            }

            $this->validatePlans($validator, $rowOf->all());
        });
    }

    /**
     * The IDP plans for the Areas of Development: new ones for the competencies
     * not yet planned, re-planning for the ones the form edits (permission
     * only), and a proposed grade that would strand existing plans.
     *
     * @param  array<int, int>  $rowOf  competency id => its row in `scores`
     */
    private function validatePlans(Validator $validator, array $rowOf): void
    {
        $plans = app(AssessmentPlanService::class);
        $rules = app(AssessmentPlanRules::class);
        $employeeId = (string) $this->input('employee_id');
        $existing = CompetencyAssessment::where('employee_id', $employeeId)
            ->where('period', $this->assessmentDate()->year)->first();

        $add = function (int $competencyId, string $field, string $message) use ($validator, $rowOf) {
            $validator->errors()->add("scores.{$rowOf[$competencyId]}.plan.{$field}", $message);
        };

        if ($message = $rules->checkGradeChange($existing, $this->matrix)) {
            $validator->errors()->add('proposed_grade', $message);

            return;
        }

        $needed = $plans->needingPlans($this->matrix, $this->scores(), $existing);
        foreach ($rules->checkNew($needed, $this->newPlans()) as $competencyId => $problems) {
            foreach ($problems as $field => $message) {
                $add($competencyId, $field, $message);
            }
        }

        $replans = $this->replans();
        if ($replans === []) {
            return;
        }

        if ($existing === null || ! $plans->canEdit($this->user(), $employeeId)) {
            foreach (array_keys($replans) as $competencyId) {
                $add($competencyId, 'mode', 'You may not change the plans this assessment created.');
            }

            return;
        }

        $unmet = $plans->unmet($this->matrix, $this->scores());
        foreach ($rules->checkReplan($existing, $replans, $this->targets(), $unmet) as $competencyId => $problems) {
            foreach ($problems as $field => $message) {
                $add($competencyId, $field, $message);
            }
        }
    }

    public function assessmentDate(): Carbon
    {
        return Carbon::parse($this->input('assessment_date'));
    }

    /** The matrix resolved during validation. */
    public function matrix(): MatrixGrade
    {
        return $this->matrix;
    }

    /**
     * The plans the form sends for Areas of Development not yet planned.
     *
     * @return array<int, array<string, mixed>> competency id => plan fields
     */
    public function newPlans(): array
    {
        return array_filter($this->plans(), fn ($plan) => empty($plan['replan']));
    }

    /**
     * The plans the form edits that this assessment already created.
     *
     * @return array<int, array<string, mixed>> competency id => plan fields
     */
    public function replans(): array
    {
        return array_filter($this->plans(), fn ($plan) => ! empty($plan['replan']));
    }

    /**
     * The matrix target level of every competency in it.
     *
     * @return array<int, CompetencyProficiencyLevel|null>
     */
    public function targets(): array
    {
        $this->matrix->loadMissing('competencies.targetProficiencyLevel');

        return $this->matrix->competencies
            ->mapWithKeys(fn ($t) => [$t->competency_id => $t->targetProficiencyLevel])
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>> competency id => the posted plan fields
     */
    private function plans(): array
    {
        return collect($this->input('scores', []))
            ->filter(fn ($row) => is_array($row['plan'] ?? null))
            ->mapWithKeys(fn ($row) => [(int) $row['competency_id'] => $row['plan']])
            ->all();
    }

    /**
     * @return array<int, string|null> competency id => the assessor's description
     */
    public function descriptions(): array
    {
        return collect($this->input('scores', []))
            ->mapWithKeys(fn ($row) => [(int) $row['competency_id'] => $row['description'] ?? null])
            ->all();
    }

    /**
     * @return array<int, int> competency id => level id (0 = level 0)
     */
    public function scores(): array
    {
        return collect($this->input('scores', []))
            ->mapWithKeys(fn ($row) => [(int) $row['competency_id'] => (int) $row['achieved_level_id']])
            ->all();
    }
}
