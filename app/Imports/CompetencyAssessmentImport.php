<?php

namespace App\Imports;

use App\Imports\Contracts\ReportsImportOutcome;
use App\Imports\Support\RenamedHeadings;
use App\Imports\Support\SkipsForeignSheets;
use App\Models\Employee;
use App\Services\Facecard\CompetencyAssessmentService;
use App\Services\Facecard\LadderLookup;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

/**
 * Imports competency assessments, scored against the Matrix Grade of each
 * employee's proposed grade. One row per employee per competency, keyed by
 * header: `employee_id`, `assessment_date`, `proposed_grade`,
 * `priority_for_development`, `competency`, `achieved_level`.
 *
 * Rows are grouped by employee + the assessment's year into one assessment.
 * The date, proposed grade and priority must agree across a group; the group
 * must score every competency of the proposed grade's matrix. An assessment is
 * all-or-nothing — one bad row skips its whole group — because a half-scored
 * assessment would give a wrong fit.
 *
 * Checked and written by the same {@see CompetencyAssessmentService} as the
 * profile drawer. Re-importing replaces that employee's assessment for the
 * year, exactly as saving the drawer again does.
 */
class CompetencyAssessmentImport implements ReportsImportOutcome, ToCollection, WithHeadingRow
{
    use SkipsForeignSheets;

    private const HEADER_FIELDS = ['assessment_date', 'proposed_grade', 'priority_for_development'];

    private int $imported = 0;

    /** @var list<array{int, string}> [line, message] */
    private array $errors = [];

    public function __construct(
        private readonly CompetencyAssessmentService $assessments,
        private readonly LadderLookup $lookup,
    ) {}

    public function collection(Collection $rows): void
    {
        // Old headings, from files downloaded before the code columns were
        // named after what they identify.
        $rows = RenamedHeadings::apply($rows, ['competency' => 'competency_code']);

        if (! $this->isOurSheet($rows, ['employee_id', 'assessment_date', 'competency_code', 'achieved_level'])) {
            return;
        }

        $groups = $this->group($rows);
        $known = $this->knownEmployees(array_unique(array_column($groups, 'employee_id')));

        foreach ($groups as $group) {
            $this->writeGroup($group, $known);
        }
    }

    public function summary(): string
    {
        return $this->imported === 0
            ? 'No competency assessment was imported.'
            : "Imported {$this->imported} competency assessment(s).";
    }

    /** @return array<int, string> */
    public function errors(): array
    {
        $errors = $this->errors;
        usort($errors, fn (array $a, array $b) => $a[0] <=> $b[0]);

        return $this->withSheetError(array_map(fn (array $e) => "Row {$e[0]}: {$e[1]}", $errors));
    }

    /**
     * Read every row and group them by employee + year. A row that can't be
     * read on its own is reported and left out of its group — which then fails
     * as incomplete, so the employee is never half-assessed.
     *
     * @return array<string, array<string, mixed>>
     */
    private function group(Collection $rows): array
    {
        $groups = [];

        foreach ($rows as $index => $raw) {
            $line = $index + 2;
            $row = collect($raw);

            $employeeId = $this->cell($row, 'employee_id');
            $dateCell = $row->get('assessment_date');
            $competencyCell = $this->cell($row, 'competency_code');
            $levelCell = $this->cell($row, 'achieved_level');

            if ($row->every(fn ($v) => trim((string) $v) === '')) {
                continue; // trailing blank row
            }

            if ($employeeId === null || $this->blank($dateCell)) {
                $this->fail($line, 'employee_id and assessment_date are required.');

                continue;
            }

            $date = $this->date($dateCell);
            if ($date === null) {
                $this->fail($line, "assessment_date '{$dateCell}' is not a date.");

                continue;
            }

            $key = $employeeId.'|'.$date->year;
            $groups[$key] ??= [
                'employee_id' => $employeeId,
                'date' => $date,
                'proposed_grade' => $this->cell($row, 'proposed_grade'),
                'priority' => $this->cell($row, 'priority_for_development'),
                'lines' => [],
                'scores' => [],
                'broken' => false,
            ];
            $group = &$groups[$key];
            $group['lines'][] = $line;

            // The assessment's own fields must read the same on every row.
            $mismatch = match (true) {
                ! $date->isSameDay($group['date']) => 'assessment_date',
                $this->cell($row, 'proposed_grade') !== $group['proposed_grade'] => 'proposed_grade',
                $this->cell($row, 'priority_for_development') !== $group['priority'] => 'priority_for_development',
                default => null,
            };

            if ($mismatch !== null) {
                $this->fail($line, "{$mismatch} differs from the other rows of {$employeeId} for {$date->year}.");
                $group['broken'] = true;
            } elseif ($competencyCell === null || $levelCell === null) {
                $this->fail($line, 'competency_code and achieved_level are required.');
                $group['broken'] = true;
            } elseif (($competency = $this->lookup->competency($competencyCell)) === null) {
                $this->fail($line, "competency_code '{$competencyCell}' matches no competency code or name.");
                $group['broken'] = true;
            } elseif (isset($group['scores'][$competency->id])) {
                $this->fail($line, "'{$competency->name_en}' is scored twice for {$employeeId} in {$date->year}.");
                $group['broken'] = true;
            } elseif (LadderLookup::isLevelZero($levelCell)) {
                $group['scores'][$competency->id] = ['line' => $line, 'level' => 0];
            } elseif (($level = $this->lookup->level($competency, $levelCell)) === null) {
                $this->fail($line, "achieved_level '{$levelCell}' is not 0 or a proficiency level of '{$competency->name_en}'.");
                $group['broken'] = true;
            } else {
                $group['scores'][$competency->id] = ['line' => $line, 'level' => $level->id];
            }

            unset($group);
        }

        return $groups;
    }

    /**
     * @param  array<string, mixed>  $group
     * @param  array<string, array{0: string|null, 1: string|null}>|null  $known  employee id => business
     *                                                                            unit + position; null when kpncorp can't be read
     */
    private function writeGroup(array $group, ?array $known): void
    {
        $first = $group['lines'][0];
        $employeeId = $group['employee_id'];
        $period = $group['date']->year;

        if ($group['broken']) {
            $this->fail($first, "assessment of {$employeeId} for {$period} skipped because of the errors on its other rows.");

            return;
        }

        $problem = match (true) {
            $known !== null && ! isset($known[$employeeId]) => "employee '{$employeeId}' does not exist.",
            $group['date']->isFuture() => 'assessment_date may not be in the future.',
            $group['proposed_grade'] === null => 'proposed_grade is required — its matrix is what the employee is assessed against.',
            mb_strlen($group['proposed_grade']) > 25 => 'proposed_grade may not exceed 25 characters.',
            ! in_array($group['priority'] ?? 'No', ['Yes', 'No'], true) => 'priority_for_development must be Yes or No.',
            default => null,
        };

        if ($problem !== null) {
            $this->fail($first, $problem);

            return;
        }

        $scores = array_map(fn (array $s) => $s['level'], $group['scores']);
        // kpncorp unreadable: only grade-wide matrices apply, as in scopeOf().
        [$businessUnit, $position] = $known[$employeeId] ?? [null, null];
        $matrix = $this->assessments->matrixFor($period, $group['proposed_grade'], $businessUnit, $position);
        $errors = $this->assessments->check($employeeId, $period, $group['proposed_grade'], $matrix, $scores);

        if ($errors !== []) {
            foreach ($errors as $key => $message) {
                $this->fail(is_int($key) ? $group['scores'][$key]['line'] : $first, $message);
            }

            return;
        }

        try {
            $this->assessments->save($employeeId, $group['date'], $group['proposed_grade'], $group['priority'] ?? 'No', $matrix, $scores);
            $this->imported++;
        } catch (\Throwable $e) {
            $this->fail($first, "assessment of {$employeeId} could not be saved — {$e->getMessage()}");
        }
    }

    /**
     * The employees that exist, each with the business unit + position its
     * matrix is picked by — one query for the whole file. Null when kpncorp
     * can't be read, in which case the ids are taken as given.
     *
     * @param  list<string>  $ids
     * @return array<string, array{0: string|null, 1: string|null}>|null
     */
    private function knownEmployees(array $ids): ?array
    {
        try {
            return Employee::whereIn('employee_id', $ids)
                ->get(['employee_id', 'group_company', 'designation_name'])
                ->mapWithKeys(fn (Employee $e) => [
                    (string) $e->employee_id => $this->assessments->scope($e->group_company, $e->designation_name),
                ])->all();
        } catch (\Throwable) {
            return null;
        }
    }

    /** A real date cell arrives as an Excel serial number; typed text is parsed. */
    private function date(mixed $value): ?Carbon
    {
        try {
            return is_numeric($value)
                ? Carbon::instance(ExcelDate::excelToDateTimeObject((float) $value))->startOfDay()
                : Carbon::parse((string) $value)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }

    private function fail(int $line, string $message): void
    {
        $this->errors[] = [$line, $message];
    }

    private function blank(mixed $value): bool
    {
        return trim((string) $value) === '';
    }

    private function cell(Collection $row, string $key): ?string
    {
        $value = trim((string) $row->get($key));

        return $value === '' ? null : $value;
    }
}
