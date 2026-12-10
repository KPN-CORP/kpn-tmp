<?php

namespace App\Exports\Templates;

use App\Models\Competency;
use App\Models\Employee;
use App\Models\MatrixGrade;
use App\Models\MatrixGradeCompetency;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * The starter workbook for a Competency Assessment import.
 *
 * An assessment is scored against the Matrix Grade of the employee's proposed
 * grade, so the reference tabs are what a filler needs to know which rows to
 * write: each period + grade's competencies with their target levels, and every
 * competency's ladder. The sample rows are one complete assessment built from
 * the latest matrix grade, so the file imports as downloaded.
 */
class CompetencyAssessmentTemplateExport implements WithMultipleSheets
{
    /**
     * @return array<int, object>
     */
    public function sheets(): array
    {
        $matrices = $this->matrices();

        return [
            GuideSheet::make('COMPETENCY ASSESSMENT — IMPORT GUIDE', [
                [
                    'heading' => 'WHAT THIS FILE IS FOR',
                    'rows' => [
                        ['', 'Recording competency assessments in bulk.', ''],
                        ['', 'Each employee is assessed against the Matrix Grade of their proposed grade: every competency in that grade\'s matrix is scored with the level the employee reached.', ''],
                        ['', 'One row is one competency for one employee. An employee whose proposed grade has seven competencies takes seven rows.', ''],
                    ],
                ],
                [
                    'heading' => 'THE SHEETS IN THIS FILE',
                    'columns' => ['Sheet', 'Fill in or reference?', 'What it is for'],
                    'rows' => [
                        ['1. Assessment', GuideSheet::IMPORTED, 'One row per employee per competency. This is the only sheet that is saved.'],
                        ['Ref - Matrix Grades', GuideSheet::REFERENCE, 'Each period + grade (+ business unit / position, when narrowed) with the competencies it expects and their target level — which rows an employee needs. An employee is scored against the most specific matrix that fits their own business unit and position.'],
                        ['Ref - Competency Levels', GuideSheet::REFERENCE, 'Every competency with its code and its own levels — what achieved_level accepts.'],
                    ],
                ],
                [
                    'heading' => 'HOW TO FILL IT IN',
                    'columns' => ['Step', 'Do this', ''],
                    'rows' => [
                        ['Step 1', 'Find the employee\'s proposed grade for the year on "Ref - Matrix Grades" and note its competencies.', ''],
                        ['Step 2', 'On "1. Assessment", write one row per competency of that grade, with the level the employee reached.', ''],
                        ['Step 3', 'Repeat the employee_id, assessment_date, proposed_grade and priority on each of that employee\'s rows.', ''],
                        ['Step 4', 'Save the file and upload it in the Import Center under "Competency Assessment".', ''],
                    ],
                ],
                [
                    'heading' => 'THE COLUMNS',
                    'columns' => ['Column', 'Required?', 'What to put in it'],
                    'rows' => [
                        ['employee_id', 'Required', 'The employee\'s ID, with its leading zeros (format the column as text).'],
                        ['assessment_date', 'Required', 'The date of the assessment, not in the future. Its year picks the matrix.'],
                        ['proposed_grade', 'Required', 'A grade that has a matrix for that year on "Ref - Matrix Grades".'],
                        ['priority_for_development', 'Optional', 'Yes or No. Blank means No.'],
                        ['competency_code', 'Required', 'The competency\'s code, or its English name if it has no code.'],
                        ['achieved_level', 'Required', '0, or the level number reached on that competency\'s ladder (1, 2, …). The level\'s code or English name also works.'],
                    ],
                ],
                [
                    'heading' => 'GOOD TO KNOW',
                    'columns' => ['Topic', 'What happens', 'Why'],
                    'rows' => [
                        ['New or existing?', 'One assessment per employee per year. Uploading one again replaces it.', 'The same as saving the form on the profile again.'],
                        ['All or nothing per employee', 'One bad row skips that employee\'s whole assessment; other employees still import.', 'A half-scored assessment would give a wrong competency fit.'],
                        ['Every competency of the grade', 'Must be scored — no more, no fewer.', 'The fit is counted over the whole matrix of the proposed grade.'],
                        ['Met or not', 'A competency is met when the level reached is at least the target.', 'How many must be met for Recommended or Need Development is set per grade, on Facecard Settings -> Matrix Grade.'],
                    ],
                ],
            ]),

            new ArraySheet(
                '1. Assessment',
                ['employee_id', 'assessment_date', 'proposed_grade', 'priority_for_development', 'competency_code', 'achieved_level'],
                $this->samples($matrices),
                ['A' => 16],
            ),

            new ArraySheet(
                'Ref - Matrix Grades',
                ['Period', 'Grade', 'Business unit', 'Position', 'Competency code', 'Competency', 'Target level', 'Target level name'],
                $this->matrixRows($matrices),
                ['D' => 30, 'F' => 34, 'H' => 30],
            ),

            new ArraySheet(
                'Ref - Competency Levels',
                ['Competency type', 'Competency code', 'Competency', 'Level (achieved_level)', 'Level code', 'Level name', 'Active'],
                MatrixGradeTemplateExport::levelRows($this->competencies()),
                ['C' => 34, 'F' => 34],
            ),
        ];
    }

    /**
     * @return Collection<int, MatrixGrade>
     */
    private function matrices()
    {
        try {
            return MatrixGrade::with(['competencies.competency', 'competencies.targetProficiencyLevel'])
                ->orderByDesc('period')->orderBy('grade')
                // The grade-wide one ('' = every unit / position) first.
                ->orderBy('business_unit')->orderBy('position')
                ->get();
        } catch (\Throwable) {
            return collect();
        }
    }

    /**
     * @return Collection<int, Competency>
     */
    private function competencies()
    {
        try {
            return Competency::with(['competencyType', 'proficiencyLevels'])->orderBy('name_en')->get();
        } catch (\Throwable) {
            return collect();
        }
    }

    /**
     * One complete assessment against the latest matrix, every competency
     * scored at its target — so the file imports as downloaded. Level 0 is
     * written as the string '0': the sheet writer drops an integer 0.
     *
     * @return list<list<string|int>>
     */
    private function samples($matrices): array
    {
        $matrix = $matrices->first();

        if ($matrix === null || $matrix->competencies->isEmpty()) {
            return [['01120000001', now()->toDateString(), '3A', 'No', 'COMP-CODE', '1']];
        }

        $employeeId = $this->sampleEmployee($matrix);

        return $matrix->competencies->map(fn (MatrixGradeCompetency $t) => [
            $employeeId,
            now()->toDateString(),
            $matrix->grade,
            'No',
            $t->competency?->code ?: $t->competency?->name_en,
            (string) ($t->targetProficiencyLevel?->sequence ?? 0),
        ])->all();
    }

    /**
     * A real employee — at the matrix's grade, unit and position when there is
     * one, so the sample is scored against that very matrix — so the sample
     * passes the existence check. A placeholder when kpncorp can't be read.
     */
    private function sampleEmployee(MatrixGrade $matrix): string
    {
        try {
            $id = Employee::where('job_level', $matrix->grade)
                ->when($matrix->business_unit, fn ($q, $v) => $q->where('group_company', $v))
                ->when($matrix->position, fn ($q, $v) => $q->where('designation_name', $v))
                ->value('employee_id')
                ?? Employee::value('employee_id');
        } catch (\Throwable) {
            $id = null;
        }

        return (string) ($id ?? '01120000001');
    }

    /**
     * @return list<list<string|int>>
     */
    private function matrixRows($matrices): array
    {
        if ($matrices->isEmpty()) {
            return [['(no matrix grade has been set up yet — Facecard Settings -> Matrix Grade)', '', '', '', '', '', '', '']];
        }

        return $matrices->flatMap(fn (MatrixGrade $m) => $m->competencies->map(fn (MatrixGradeCompetency $t) => [
            $m->period,
            $m->grade,
            $m->business_unit ?? '(all)',
            $m->position ?? '(all)',
            (string) ($t->competency?->code ?? ''),
            (string) ($t->competency?->name_en ?? ''),
            (string) ($t->targetProficiencyLevel?->sequence ?? 0),
            $t->targetProficiencyLevel?->name_en ?? '(no level expected yet)',
        ]))->values()->all();
    }
}
