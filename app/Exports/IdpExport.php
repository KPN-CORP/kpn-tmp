<?php

namespace App\Exports;

use App\Enums\UnitOfMeasurement;
use App\Models\Employee;
use App\Models\IdpApproval;
use App\Models\IndividualDevelopmentPlan;
use App\Services\Idp\IdpStageService;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;

/**
 * Exports one employee's development plans for ONE cycle — the same cycle the
 * screen was showing, so the file matches what was on it.
 *
 * It carries the two-stage state as well as the plan itself: a sheet that shows
 * a realization date without saying whether it was approved misreports the work.
 */
class IdpExport implements FromCollection, WithHeadings, WithMapping
{
    /** plan id => its result approval status */
    private array $resultStatus = [];

    /** Whose plans these are, resolved once for the identity columns. */
    private ?Employee $employee = null;

    public function __construct(
        private readonly string $employeeId,
        private readonly ?int $packageId = null,
        private readonly IdpStageService $stage = new IdpStageService,
    ) {}

    public function collection(): Collection
    {
        $packageId = $this->packageId ?? $this->stage->currentPackage()?->id;

        // Read defensively: kpncorp being unreachable must not fail the export,
        // it only leaves the identity columns blank.
        try {
            $this->employee = Employee::where('employee_id', $this->employeeId)->first();
        } catch (\Throwable) {
            $this->employee = null;
        }

        $plans = IndividualDevelopmentPlan::with('developmentModel:id,name')
            ->where('employee_id', $this->employeeId)
            ->when(
                $packageId,
                fn ($q) => $q->whereIn('development_model_id', $this->stage->modelIdsFor($packageId) ?: [0]),
                // No cycle at all to scope by — export nothing rather than
                // silently mixing every cycle together.
                fn ($q) => $q->whereRaw('1 = 0'),
            )
            ->orderBy('development_model_id')
            ->orderByDesc('id')
            ->get();

        $this->resultStatus = IdpApproval::result()
            ->whereIn('individual_development_plan_id', $plans->pluck('id'))
            // Ascending, so the latest round of each result is the one kept.
            ->orderBy('id')
            ->pluck('status', 'individual_development_plan_id')
            ->all();

        return $plans;
    }

    public function headings(): array
    {
        return [
            // Identity first: a sheet pulled for one person is read, mailed on
            // and filed next to other people's, so every row says whose it is.
            'Name', 'NIK', 'Business Unit',
            'Development Model', 'Competency Type', 'Competency Name', 'Development Program',
            'Review Tools', 'Expected Outcome', 'Target', 'UoM', 'Start', 'End',
            'Planning Approved', 'Realization', 'Achievement', 'Result / Evidence', 'Result Approval',
        ];
    }

    /**
     * @param  IndividualDevelopmentPlan  $plan
     */
    public function map($plan): array
    {
        $result = $this->resultStatus[$plan->id] ?? null;

        return [
            $this->employee?->fullname,
            $this->employeeId,
            $this->employee?->group_company,
            $plan->developmentModel?->name,
            $plan->competency_type,
            $plan->competency_name,
            $plan->development_program,
            $plan->review_tools,
            $plan->expected_outcome,
            $plan->target,
            // The English label, not the stored key: a spreadsheet is read by a
            // person, and `times` is not what the screen calls it.
            UnitOfMeasurement::tryFrom((string) $plan->uom)?->labelEn(),
            $plan->time_frame_start?->toDateString(),
            $plan->time_frame_end?->toDateString(),
            $plan->planning_approved_at?->toDateString() ?? 'Not approved',
            $plan->realization_date?->toDateString(),
            // In the plan's own unit, which the UoM column beside the target
            // already names - so the number travels bare rather than repeating it.
            $plan->achievement,
            $plan->result_evidence,
            // A row with no approval has either not been filed or not been sent;
            // the realization column beside it says which.
            match ($result) {
                'pending' => 'Awaiting approval',
                'approved' => 'Approved',
                'rejected' => 'Rejected',
                default => $plan->realization_date ? 'Not submitted' : '—',
            },
        ];
    }
}
