<?php

namespace App\Exports;

use App\Models\CompetencyAssessment;
use App\Models\Employee;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;

/**
 * Exports a (scoped, filtered) employee query to a spreadsheet.
 */
class EmployeeExport implements FromCollection, WithHeadings, WithMapping
{
    /** employee_id => the priority on their latest assessment. */
    private array $priority = [];

    /**
     * @param  bool  $withPriority  whether the viewer may see Priority for
     *                              Development; the column is absent entirely
     *                              when they may not, rather than blank.
     */
    public function __construct(
        private readonly Builder $query,
        private readonly bool $withPriority = false,
    ) {}

    public function collection(): Collection
    {
        $employees = $this->query->orderBy('fullname')->get();

        if ($this->withPriority) {
            $this->priority = CompetencyAssessment::whereIn('employee_id', $employees->pluck('employee_id'))
                // Ascending, so the latest period is the one each key keeps.
                ->orderBy('period')
                ->pluck('priority_for_development', 'employee_id')
                ->all();
        }

        return $employees;
    }

    public function headings(): array
    {
        return array_merge(
            ['Employee ID', 'Name', 'Business Unit', 'Company', 'Designation', 'Job Level', 'Unit', 'Email'],
            $this->withPriority ? ['Priority for Development'] : [],
        );
    }

    /**
     * @param  Employee  $employee
     */
    public function map($employee): array
    {
        return array_merge([
            $employee->employee_id,
            $employee->fullname,
            $employee->group_company,
            $employee->company_name,
            $employee->designation_name,
            $employee->job_level,
            $employee->unit,
            $employee->email,
        ], $this->withPriority ? [$this->priority[$employee->employee_id] ?? null] : []);
    }
}
