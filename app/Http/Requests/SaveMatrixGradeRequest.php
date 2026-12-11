<?php

namespace App\Http\Requests;

use App\Models\Competency;
use App\Models\CompetencyProficiencyLevel;
use App\Models\MatrixGrade;
use App\Services\Facecard\MatrixGradeRules;
use App\Services\Facecard\VerdictRange;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * One matrix-grade cell (period + grade, optionally narrowed to a business
 * unit and/or a position) and its competency targets, as the
 * Facecard Settings -> Matrix Grade drawer posts it.
 *
 * The target level is posted as 0 for level 0 (stored as null) or a rung id.
 * The cross-master rules live in {@see MatrixGradeRules}, which the Import
 * Center's matrix-grade importer runs too; the Vue mirrors them.
 */
class SaveMatrixGradeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // gated by the route's permission middleware
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->grade)) {
            $this->merge(['grade' => trim($this->grade)]);
        }

        // Blank = "every unit" / "every position".
        foreach (['business_unit', 'position'] as $field) {
            $value = is_string($this->input($field)) ? trim($this->input($field)) : $this->input($field);
            $this->merge([$field => $value === '' ? null : $value]);
        }
    }

    public function rules(): array
    {
        $current = $this->route('matrixGrade');

        return [
            'period' => ['required', 'integer', 'between:2000,2100'],
            'grade' => [
                'required', 'string', 'max:25',
                Rule::unique('matrix_grades', 'grade')
                    ->where('period', (int) $this->input('period'))
                    // Blank is stored as '' (see the MatrixGrade accessors).
                    ->where('business_unit', (string) $this->input('business_unit'))
                    ->where('position', (string) $this->input('position'))
                    ->ignore($current?->id),
            ],
            'business_unit' => ['nullable', 'string', 'max:100'],
            'position' => ['nullable', 'string', 'max:255'],
            // The verdict cut-offs, as counts of competencies met; checked
            // against the number of competencies in the after-hook.
            'recommended_min' => ['required', 'integer', 'min:1'],
            'need_development_min' => ['required', 'integer', 'min:1'],
            'competencies' => ['required', 'array', 'min:1'],
            'competencies.*.competency_id' => ['required', 'integer', 'distinct', 'exists:competencies,id'],
            // 0 = level 0 (no rung expected); anything else must be a rung,
            // which the after-hook checks (an `exists` rule would refuse 0).
            'competencies.*.target_proficiency_level_id' => ['required', 'integer', 'min:0'],
        ];
    }

    public function messages(): array
    {
        return [
            'grade.unique' => 'This grade already has a matrix for the selected period, business unit and position.',
            'recommended_min.required' => 'Set how many competencies must be met for Recommended.',
            'need_development_min.required' => 'Set how many competencies must be met for Need Development.',
            'recommended_min.min' => 'Recommended must start at 1 or more competencies met.',
            'need_development_min.min' => 'Need Development must start at 1 or more competencies met.',
            'competencies.required' => 'Add at least one competency.',
            'competencies.min' => 'Add at least one competency.',
            'competencies.*.competency_id.required' => 'Pick a competency.',
            'competencies.*.competency_id.distinct' => 'This competency is listed twice.',
            'competencies.*.target_proficiency_level_id.required' => 'Pick a target proficiency level.',
            'competencies.*.target_proficiency_level_id.min' => 'The target proficiency level cannot be below 0.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            /** @var MatrixGrade|null $current */
            $current = $this->route('matrixGrade');
            $stored = $current?->competencies()->get() ?? collect();
            $storedCompetencies = $stored->pluck('competency_id')->all();
            $storedLevels = $stored->pluck('target_proficiency_level_id')->all();

            $rules = app(MatrixGradeRules::class);

            $ranges = VerdictRange::errors(
                (int) $this->input('recommended_min'),
                (int) $this->input('need_development_min'),
                count($this->input('competencies', [])),
            );
            foreach ($ranges as $field => $message) {
                $validator->errors()->add($field, $message);
            }

            if ($error = $rules->gradeError($this->input('grade'), $current)) {
                $validator->errors()->add('grade', $error);
            }

            foreach ($rules->scopeErrors($this->input('business_unit'), $this->input('position'), $current) as $field => $message) {
                $validator->errors()->add($field, $message);
            }

            $rows = collect($this->input('competencies', []));
            $competencies = Competency::whereIn('id', $rows->pluck('competency_id'))->get()->keyBy('id');
            $levels = CompetencyProficiencyLevel::whereIn('id', $rows->pluck('target_proficiency_level_id')->filter())
                ->withExists('keyBehaviors')->get()->keyBy('id');

            foreach ($rows as $i => $row) {
                $levelId = (int) $row['target_proficiency_level_id'];
                $level = $levelId === 0 ? null : ($levels[$levelId] ?? null);

                // `exists` can't be a rule (it would refuse 0), so it is checked here.
                if ($levelId !== 0 && $level === null) {
                    $validator->errors()->add("competencies.$i.target_proficiency_level_id", 'The selected proficiency level does not exist.');

                    continue;
                }

                $errors = $rules->targetErrors(
                    $competencies[(int) $row['competency_id']],
                    $level,
                    $storedCompetencies,
                    $storedLevels,
                );

                foreach ($errors as $field => $message) {
                    $validator->errors()->add("competencies.$i.$field", $message);
                }
            }
        });
    }
}
