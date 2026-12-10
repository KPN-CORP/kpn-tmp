<?php

namespace App\Exports\Templates;

use App\Models\Competency;
use App\Models\CompetencyProficiencyLevel;
use App\Services\CorporateScopeService;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * The starter workbook for a Matrix Grade import (Facecard Settings).
 *
 * One row per target: a period, a grade, a competency and the level expected
 * of it. The reference tabs carry what each of those columns is checked
 * against — the competencies with their own ladders, and the corporate grades —
 * read live, so the sample rows and the lookups fit the environment the file
 * was downloaded from.
 */
class MatrixGradeTemplateExport implements WithMultipleSheets
{
    public function __construct(private readonly CorporateScopeService $corporate) {}

    /**
     * @return array<int, object>
     */
    public function sheets(): array
    {
        $competencies = $this->competencies();
        $grades = $this->corporate->grades();

        return [
            GuideSheet::make('MATRIX GRADE — IMPORT GUIDE', [
                [
                    'heading' => 'WHAT THIS FILE IS FOR',
                    'rows' => [
                        ['', 'Setting, for each period and grade, which competencies are expected and at which proficiency level.', ''],
                        ['', 'One row is one competency for one grade. A grade with nine competencies takes nine rows.', ''],
                    ],
                ],
                [
                    'heading' => 'THE SHEETS IN THIS FILE',
                    'columns' => ['Sheet', 'Fill in or reference?', 'What it is for'],
                    'rows' => [
                        ['1. Matrix Grade', GuideSheet::IMPORTED, 'One row per competency per grade. This is the only sheet that is saved.'],
                        ['Ref - Competency Levels', GuideSheet::REFERENCE, 'Every competency with its code and its own proficiency levels — what the competency_code and target_level columns accept.'],
                        ['Ref - Grades', GuideSheet::REFERENCE, 'The corporate grades — what the grade column accepts.'],
                        ['Ref - Positions', GuideSheet::REFERENCE, 'Every business unit with the positions held in it — what the business_unit and position columns accept.'],
                    ],
                ],
                [
                    'heading' => 'HOW TO FILL IT IN',
                    'columns' => ['Step', 'Do this', ''],
                    'rows' => [
                        ['Step 1', 'Look up the competencies and their levels on "Ref - Competency Levels".', ''],
                        ['Step 2', 'On "1. Matrix Grade", replace the example rows with your own — one row per competency per grade.', ''],
                        ['Step 3', 'Save the file and upload it in the Import Center under "Matrix Grade".', ''],
                    ],
                ],
                [
                    'heading' => 'THE COLUMNS',
                    'columns' => ['Column', 'Required?', 'What to put in it'],
                    'rows' => [
                        ['period', 'Required', 'The year, e.g. 2026.'],
                        ['grade', 'Required', 'A corporate grade, exactly as on "Ref - Grades" (e.g. 3A).'],
                        ['business_unit', 'Optional', 'Narrows the matrix to one business unit, as on "Ref - Positions". Blank = every business unit.'],
                        ['position', 'Optional', 'Narrows the matrix to one position, as on "Ref - Positions" (inside the business unit, when one is given). Blank = every position.'],
                        ['competency_code', 'Required', 'The competency\'s code, or its English name if it has no code.'],
                        ['target_level', 'Required', '0 when no level is expected yet; otherwise the level number on that competency\'s ladder (1, 2, …). The level\'s code or English name also works.'],
                        ['recommended_min', 'Optional', 'How many of the grade\'s competencies must be met for Recommended. Same value on every row of the grade.'],
                        ['need_development_min', 'Optional', 'How many must be met for Need Development (at or below recommended_min). Fewer is Not Recommended. Leave both blank to keep the grade\'s ranges, or — for a new grade — use the suggestion.'],
                    ],
                ],
                GuideSheet::goodToKnow(
                    'Rows are grouped by period + grade + business unit + position; each combination is its own matrix. An employee is assessed against the most specific one that fits their own business unit and position. Within a group, a competency the grade already has gets its level updated; any other is added to the grade, which is created if it does not exist yet.',
                    [
                        [
                            'Competencies you leave out',
                            'Stay on the grade, untouched.',
                            'So a file with only a few rows is always safe. Remove a competency from a grade on the Matrix Grade screen.',
                        ],
                        [
                            'Inactive competencies or levels',
                            'Refused for a new pick.',
                            'One a grade already uses can be re-stated, so switching a master off never blocks an upload.',
                        ],
                    ],
                ),
            ]),

            new ArraySheet(
                '1. Matrix Grade',
                ['period', 'grade', 'business_unit', 'position', 'competency_code', 'target_level', 'recommended_min', 'need_development_min'],
                $this->samples($competencies, $grades),
            ),

            new ArraySheet(
                'Ref - Competency Levels',
                ['Competency type', 'Competency code', 'Competency', 'Level (target_level)', 'Level code', 'Level name', 'Active'],
                self::levelRows($competencies),
                ['C' => 34, 'F' => 34],
            ),

            new ArraySheet(
                'Ref - Grades',
                ['Grade'],
                $grades === []
                    ? [['(the corporate grades could not be read)']]
                    : array_map(fn (string $grade) => [$grade], $grades),
            ),

            new ArraySheet(
                'Ref - Positions',
                ['Business unit (business_unit)', 'Position (position)'],
                $this->positionRows(),
                ['A' => 24, 'B' => 60],
            ),
        ];
    }

    /**
     * @return Collection<int, Competency>
     */
    private function competencies(): Collection
    {
        try {
            return Competency::with(['competencyType', 'proficiencyLevels'])->orderBy('name_en')->get();
        } catch (\Throwable) {
            return collect();
        }
    }

    /**
     * Sample rows built from real masters, so the file imports as downloaded:
     * one grade, its first active competencies at their first level, plus one
     * at level 0.
     *
     * @param  Collection<int, Competency>  $competencies
     * @param  list<string>  $grades
     * @return list<list<string|int>>
     */
    private function samples(Collection $competencies, array $grades): array
    {
        $year = (int) now()->format('Y');
        $grade = $grades[0] ?? '3A';

        $usable = $competencies
            ->filter(fn (Competency $c) => $c->is_active && $c->proficiencyLevels->contains('is_active', true))
            ->take(2)
            ->values();

        if ($usable->isEmpty()) {
            return [[$year, $grade, '', '', 'COMP-CODE', 1]];
        }

        $rows = $usable->map(fn (Competency $c) => [
            $year,
            $grade,
            // Blank scope = every business unit / every position.
            '',
            '',
            $c->code ?: $c->name_en,
            $c->proficiencyLevels->firstWhere('is_active', true)->sequence,
        ])->all();

        // Level 0 shown on the next grade, so the sample never lists one
        // competency twice for the same grade. Written as the string '0': the
        // sheet writer drops an integer 0 as if the cell were empty.
        if (isset($grades[1])) {
            $rows[] = [$year, $grades[1], '', '', $usable[0]->code ?: $usable[0]->name_en, '0'];
        }

        return $rows;
    }

    /**
     * @return list<list<string>>
     */
    private function positionRows(): array
    {
        $rows = [];
        foreach ($this->corporate->positionsByBusinessUnit() as $unit => $positions) {
            foreach ($positions as $position) {
                $rows[] = [$unit, $position];
            }
        }

        return $rows ?: [['(the corporate positions could not be read)', '']];
    }

    /**
     * Every competency with its own ladder, level 0 first — the lookup tab the
     * Competency Assessment template carries too.
     *
     * @param  Collection<int, Competency>  $competencies  with competencyType + proficiencyLevels
     * @return list<list<string|int>>
     */
    public static function levelRows(Collection $competencies): array
    {
        if ($competencies->isEmpty()) {
            return [['(no competency has been created yet)', '', '', '', '', '', '']];
        }

        return $competencies->flatMap(function (Competency $c) {
            $base = [(string) ($c->competencyType?->name_en ?? ''), (string) ($c->code ?? ''), $c->name_en];

            // Level 0 is always accepted, rung or no rung.
            return collect([[...$base, '0', '', '(no level expected yet)', 'yes']])
                ->concat($c->proficiencyLevels->map(fn (CompetencyProficiencyLevel $l) => [
                    ...$base,
                    $l->sequence,
                    (string) ($l->code ?? ''),
                    $l->name_en,
                    $l->is_active && $c->is_active ? 'yes' : 'no',
                ]));
        })->values()->all();
    }
}
