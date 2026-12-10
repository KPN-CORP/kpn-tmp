<?php

namespace App\Imports;

use App\Imports\Contracts\ReportsImportOutcome;
use App\Imports\Support\RenamedHeadings;
use App\Imports\Support\SkipsForeignSheets;
use App\Models\Competency;
use App\Models\CompetencyProficiencyLevel;
use App\Models\MatrixGrade;
use App\Services\Facecard\LadderLookup;
use App\Services\Facecard\MatrixGradeRules;
use App\Services\Facecard\MatrixGradeSettingService;
use App\Services\Facecard\VerdictRange;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;

/**
 * Bulk-import the competency matrix per grade (Facecard Settings -> Matrix
 * Grade). One row per target, keyed by header: `period`, `grade`, `competency`,
 * `target_level`, plus the optional `business_unit` / `position` that narrow
 * the matrix (blank = every unit / every position).
 *
 * - `competency` is the competency's code or its English name (code first).
 * - `target_level` is `0` for level 0, or the rung's number on that
 *   competency's ladder (1, 2, …) — or its code or English name.
 *
 * Rows are grouped by period + grade + business unit + position (each is its
 * own matrix), and each group is **merged** into that
 * grade: a competency the grade already holds has its target updated, a new
 * one is added, and nothing the file leaves out is removed. A partial file is
 * therefore always safe; taking a competency off a grade is done on the Matrix
 * Grade screen.
 *
 * Two optional columns, `recommended_min` and `need_development_min`, set the
 * grade's verdict cut-offs (counts of competencies met). They must read the
 * same on every row of a grade, and are checked against the grade's
 * competency count after the merge ({@see VerdictRange}). Left blank, the grade
 * keeps what it stores — or, for a new grade, gets the suggestion.
 *
 * Every target runs the same {@see MatrixGradeRules} the screen does, and the
 * write goes through the same {@see MatrixGradeSettingService::save()}.
 */
class MatrixGradeImport implements ReportsImportOutcome, ToCollection, WithHeadingRow
{
    use SkipsForeignSheets;

    private int $gradesCreated = 0;

    private int $gradesUpdated = 0;

    private int $targetsAdded = 0;

    private int $targetsUpdated = 0;

    /** @var list<array{int, string}> [line, message] — sorted by line on the way out */
    private array $errors = [];

    /** @var array<string, int> period|grade|competency id => first line using it */
    private array $seen = [];

    public function __construct(
        private readonly MatrixGradeSettingService $matrix,
        private readonly MatrixGradeRules $rules,
        private readonly LadderLookup $lookup,
    ) {}

    public function collection(Collection $rows): void
    {
        // Old headings, from files downloaded before the code columns were
        // named after what they identify.
        $rows = RenamedHeadings::apply($rows, ['competency' => 'competency_code']);

        // `target_level_name` rules out the Competency Assessment template's
        // "Ref - Matrix Grades" tab, which carries the four columns too.
        if (! $this->isOurSheet($rows, ['period', 'grade', 'competency_code', 'target_level'], ['target_level_name'])) {
            return;
        }

        /** @var array<string, array{period: int, grade: string, targets: list<array{line: int, competency: Competency, level: ?CompetencyProficiencyLevel}>}> $groups */
        $groups = [];

        foreach ($rows as $index => $row) {
            $line = $index + 2;
            $target = $this->resolve($line, collect($row));

            if ($target === null) {
                continue;
            }

            $key = $target['period'].'|'.mb_strtolower($target['grade'])
                .'|'.mb_strtolower((string) $target['business_unit']).'|'.mb_strtolower((string) $target['position']);
            $groups[$key] ??= ['period' => $target['period'], 'grade' => $target['grade'], 'business_unit' => $target['business_unit'], 'position' => $target['position'], 'targets' => [], 'ranges' => null, 'rangeLine' => null, 'broken' => false];

            // The verdict cut-offs, optional, and the same on every row of a grade.
            $ranges = $this->ranges($line, collect($row));
            if ($ranges === false) {
                $groups[$key]['broken'] = true;
            } elseif ($ranges !== null) {
                if ($groups[$key]['ranges'] === null) {
                    $groups[$key]['ranges'] = $ranges;
                    $groups[$key]['rangeLine'] = $line;
                } elseif ($groups[$key]['ranges'] !== $ranges) {
                    $this->fail($line, "recommended_min / need_development_min differ from row {$groups[$key]['rangeLine']} of {$this->label($target)}.");
                    $groups[$key]['broken'] = true;
                }
            }

            $groups[$key]['targets'][] = [
                'line' => $line,
                'competency' => $target['competency'],
                'level' => $target['level'],
            ];
        }

        foreach ($groups as $group) {
            if ($group['broken']) {
                continue; // the reason is already reported on its row
            }

            $this->writeGrade($group, $group['targets'], $group['ranges'], $group['rangeLine']);
        }
    }

    public function summary(): string
    {
        $targets = $this->targetsAdded + $this->targetsUpdated;

        if ($targets === 0) {
            return 'No matrix grade target was imported.';
        }

        $grades = $this->gradesCreated + $this->gradesUpdated;

        return "Imported {$targets} target(s) across {$grades} grade(s): "
            ."{$this->gradesCreated} grade(s) created, {$this->targetsAdded} target(s) added, "
            ."{$this->targetsUpdated} updated.";
    }

    /** @return array<int, string> */
    public function errors(): array
    {
        // Grade-level problems are found after every row has been read, so put
        // the messages back in row order.
        $errors = $this->errors;
        usort($errors, fn (array $a, array $b) => $a[0] <=> $b[0]);

        return $this->withSheetError(array_map(fn (array $e) => "Row {$e[0]}: {$e[1]}", $errors));
    }

    /**
     * Read one row into a period, grade, competency and level, or report why it
     * can't be. Null means the row is skipped (a blank row included).
     *
     * @return array{period: int, grade: string, business_unit: ?string, position: ?string, competency: Competency, level: ?CompetencyProficiencyLevel}|null
     */
    private function resolve(int $line, Collection $row): ?array
    {
        $period = $this->cell($row, 'period');
        $grade = $this->cell($row, 'grade');
        // Blank = every unit / every position; spelled as the master spells it.
        $businessUnit = $this->rules->canonicalBusinessUnit($this->cell($row, 'business_unit'));
        $position = $this->rules->canonicalPosition($this->cell($row, 'position'));
        $competencyCell = $this->cell($row, 'competency_code');
        $levelCell = $this->cell($row, 'target_level');

        if ($period === null && $grade === null && $competencyCell === null && $levelCell === null) {
            return null; // trailing blank row, not a mistake
        }

        $missing = array_keys(array_filter(
            ['period' => $period, 'grade' => $grade, 'competency_code' => $competencyCell, 'target_level' => $levelCell],
            fn ($value) => $value === null,
        ));

        if ($missing !== []) {
            return $this->fail($line, implode(', ', $missing).' '.(count($missing) === 1 ? 'is' : 'are').' required.');
        }

        $year = filter_var($period, FILTER_VALIDATE_INT);
        if ($year === false || $year < 2000 || $year > 2100) {
            return $this->fail($line, "period '{$period}' must be a year between 2000 and 2100.");
        }

        if (mb_strlen($grade) > 25) {
            return $this->fail($line, 'grade may not exceed 25 characters.');
        }

        if ($businessUnit !== null && mb_strlen($businessUnit) > 100) {
            return $this->fail($line, 'business_unit may not exceed 100 characters.');
        }

        if ($position !== null && mb_strlen($position) > 255) {
            return $this->fail($line, 'position may not exceed 255 characters.');
        }

        $competency = $this->lookup->competency($competencyCell);

        if ($competency === null) {
            return $this->fail($line, "competency_code '{$competencyCell}' matches no competency code or name.");
        }

        $level = null;
        if (! LadderLookup::isLevelZero($levelCell)) {
            $level = $this->lookup->level($competency, $levelCell);

            if ($level === null) {
                return $this->fail($line, "target_level '{$levelCell}' is not 0 or a proficiency level of '{$competency->name_en}'.");
            }
        }

        $cell = ['period' => $year, 'grade' => $grade, 'business_unit' => $businessUnit, 'position' => $position];

        $key = $year.'|'.mb_strtolower($grade).'|'.mb_strtolower((string) $businessUnit).'|'.mb_strtolower((string) $position).'|'.$competency->id;
        if (isset($this->seen[$key])) {
            return $this->fail($line, "'{$competency->name_en}' for {$this->label($cell)} is already listed on row {$this->seen[$key]}.");
        }
        $this->seen[$key] = $line;

        return $cell + ['competency' => $competency, 'level' => $level];
    }

    /**
     * Merge one grade's rows into what it already stores and save it.
     *
     * @param  array{period: int, grade: string, business_unit: ?string, position: ?string}  $cell
     * @param  list<array{line: int, competency: Competency, level: ?CompetencyProficiencyLevel}>  $targets
     */
    private function writeGrade(array $cell, array $targets, ?array $ranges = null, ?int $rangeLine = null): void
    {
        ['period' => $period, 'grade' => $grade, 'business_unit' => $businessUnit, 'position' => $position] = $cell;

        $current = MatrixGrade::with('competencies')->forScope($period, $grade, $businessUnit, $position)->first();

        $problems = array_values(array_filter([
            $this->rules->gradeError($grade, $current),
            ...array_values($this->rules->scopeErrors($businessUnit, $position, $current)),
        ]));

        if ($problems !== []) {
            foreach ($targets as $target) {
                $this->fail($target['line'], implode(' ', $problems));
            }

            return;
        }

        $stored = $current?->competencies ?? collect();
        $storedCompetencies = $stored->pluck('competency_id')->all();
        $storedLevels = $stored->pluck('target_proficiency_level_id')->all();

        // Start from what the grade holds (as the screen posts it, 0 = level 0)
        // and lay the file's rows over it.
        $merged = $stored->mapWithKeys(fn ($t) => [
            $t->competency_id => (int) ($t->target_proficiency_level_id ?? 0),
        ])->all();

        $added = 0;
        $updated = 0;

        foreach ($targets as $target) {
            $competency = $target['competency'];
            $errors = $this->rules->targetErrors($competency, $target['level'], $storedCompetencies, $storedLevels);

            if ($errors !== []) {
                $this->fail($target['line'], implode(' ', $errors));

                continue;
            }

            $levelId = $target['level']?->id ?? 0;

            // A competency the grade already holds counts as updated even when
            // its level is unchanged, so re-uploading a file reads as handled.
            array_key_exists($competency->id, $merged) ? $updated++ : $added++;

            $merged[$competency->id] = $levelId;
        }

        if ($added + $updated === 0) {
            return;
        }

        if ($ranges !== null) {
            $problems = VerdictRange::errors($ranges['recommended_min'], $ranges['need_development_min'], count($merged));
            if ($problems !== []) {
                $this->fail($rangeLine ?? $targets[0]['line'], implode(' ', $problems));

                return;
            }
        }

        try {
            $this->matrix->save($current, [
                'period' => $period,
                'grade' => $current?->grade ?? $grade,
                'business_unit' => $current?->business_unit ?? $businessUnit,
                'position' => $current?->position ?? $position,
            ] + ($ranges ?? []) + [
                'competencies' => collect($merged)->map(fn ($levelId, $competencyId) => [
                    'competency_id' => $competencyId,
                    'target_proficiency_level_id' => $levelId,
                ])->values()->all(),
            ]);
        } catch (\Throwable $e) {
            foreach ($targets as $target) {
                $this->fail($target['line'], "could not be saved — {$e->getMessage()}");
            }

            return;
        }

        $current === null ? $this->gradesCreated++ : $this->gradesUpdated++;
        $this->targetsAdded += $added;
        $this->targetsUpdated += $updated;
    }

    /**
     * The row's verdict cut-offs: null when both cells are blank, false when
     * they can't be read (already reported), else the pair.
     *
     * @return array{recommended_min: int, need_development_min: int}|false|null
     */
    private function ranges(int $line, Collection $row): array|false|null
    {
        $recommended = $this->cell($row, 'recommended_min');
        $needDevelopment = $this->cell($row, 'need_development_min');

        if ($recommended === null && $needDevelopment === null) {
            return null;
        }

        if ($recommended === null || $needDevelopment === null) {
            $this->fail($line, 'recommended_min and need_development_min go together — fill both or neither.');

            return false;
        }

        if (! ctype_digit($recommended) || ! ctype_digit($needDevelopment)) {
            $this->fail($line, 'recommended_min and need_development_min must be whole numbers.');

            return false;
        }

        return ['recommended_min' => (int) $recommended, 'need_development_min' => (int) $needDevelopment];
    }

    /**
     * "2026 / 3A", plus the scope when it is narrowed: "2026 / 3A / Cement / Plant Manager".
     *
     * @param  array{period: int, grade: string, business_unit?: ?string, position?: ?string}  $cell
     */
    private function label(array $cell): string
    {
        return implode(' / ', array_filter([
            $cell['period'], $cell['grade'], $cell['business_unit'] ?? null, $cell['position'] ?? null,
        ], fn ($part) => $part !== null && $part !== ''));
    }

    private function fail(int $line, string $message): null
    {
        $this->errors[] = [$line, $message];

        return null;
    }

    private function cell(Collection $row, string $key): ?string
    {
        $value = trim((string) $row->get($key));

        return $value === '' ? null : $value;
    }
}
