<?php

namespace App\Exports\Templates;

use App\Models\ApprovalSuperior;
use App\Models\Employee;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * The starter workbook for the Approval Layer import.
 *
 * The Import Layer drawer explained the columns in a sentence and then handed
 * the user nothing to start from, which is what testing reported. This is that
 * file.
 *
 * Unlike the master templates it carries no catalogue to pick from: every value
 * here is an employee NIK, and there are thousands. What it does carry is the
 * chains that are already overridden — a bounded list, and the one thing worth
 * seeing before editing, since re-uploading a NIK replaces its whole chain.
 */
class ApprovalLayerTemplateExport implements WithMultipleSheets
{
    /** How many layer columns the sample sheet offers. The importer reads 10. */
    private const SAMPLE_LAYERS = 5;

    /**
     * @return array<int, object>
     */
    public function sheets(): array
    {
        return [
            GuideSheet::make('APPROVAL LAYER — IMPORT GUIDE', [
                [
                    'heading' => 'WHAT THIS FILE IS FOR',
                    'rows' => [
                        ['', 'Setting who approves an employee\'s development plan, and in what order.', ''],
                        ['', 'One row per employee. layer_1 decides first; if they approve it moves to layer_2, and so on.', ''],
                        ['', 'Every value is a NIK (employee id) — the employee\'s own in the first column, an approver\'s in the rest.', ''],
                    ],
                ],
                [
                    'heading' => 'THE SHEETS IN THIS FILE',
                    'columns' => ['Sheet', 'Fill in or reference?', 'What it is for'],
                    'rows' => [
                        [
                            '1. Approval Layer',
                            GuideSheet::IMPORTED,
                            'One row per employee. This is the only sheet that is saved.',
                        ],
                        [
                            'Ref - Current Layers',
                            GuideSheet::REFERENCE,
                            'The chains already overridden, with the names behind each NIK. Employees not listed here fall back to their corporate manager.',
                        ],
                    ],
                ],
                [
                    'heading' => 'HOW TO FILL IT IN',
                    'columns' => ['Step', 'Do this', ''],
                    'rows' => [
                        ['Step 1', 'Open "Ref - Current Layers" to see which employees already have a chain set by hand.', ''],
                        ['Step 2', 'On "1. Approval Layer", put the employee\'s NIK in the nik column.', ''],
                        ['Step 3', 'Put the first approver\'s NIK in layer_1, the second in layer_2, and so on. Leave the rest blank.', ''],
                        ['Step 4', 'Save the file and upload it with "Import Layer" on the Approval Layer screen.', ''],
                    ],
                ],
                [
                    'heading' => 'THE COLUMNS',
                    'columns' => ['Column', 'Required?', 'What to put in it'],
                    'rows' => [
                        ['nik', 'Required', 'The NIK of the employee whose chain this is. employee_id works as a column name too.'],
                        ['layer_1', 'Required', 'The NIK of the first approver. A row with no approver at all is rejected.'],
                        ['layer_2', 'Optional', 'The NIK of the second approver. Leave blank for a one-layer chain.'],
                        ['layer_3 … layer_5', 'Optional', 'Further approvers, in order. Add layer_6 and beyond as columns if you need them — up to layer_10 is read.'],
                    ],
                ],
                [
                    'heading' => 'GOOD TO KNOW',
                    'columns' => ['Topic', 'What happens', 'Why'],
                    'rows' => [
                        [
                            'New or existing?',
                            'A NIK that already has a chain has it REPLACED by the row; any other NIK gets a new one.',
                            'The chain is a list, so it is set as a whole rather than added to.',
                        ],
                        [
                            'Removing a layer',
                            'Leave its column blank and upload again.',
                            'Whatever the row lists becomes the entire chain. Blank columns are dropped.',
                        ],
                        [
                            'Gaps in the middle',
                            'They close up.',
                            'layer_1 and layer_3 with layer_2 blank gives a two-layer chain, not a gap.',
                        ],
                        [
                            'A row with a problem',
                            'Only that row is skipped.',
                            'Every other row still imports, and the change log on the Approval Layer screen records what was applied.',
                        ],
                        [
                            'No row for an employee',
                            'Nothing changes for them.',
                            'They keep whatever chain they have — an override if one was set, otherwise their corporate manager.',
                        ],
                    ],
                ],
            ]),

            new ArraySheet(
                '1. Approval Layer',
                $this->headings(),
                $this->samples(),
            ),

            new ArraySheet(
                'Ref - Current Layers',
                ['nik', 'Employee', 'layer_1', 'Approver 1', 'layer_2', 'Approver 2', 'Further layers'],
                $this->currentLayers(),
                ['B' => 28, 'D' => 28, 'F' => 28, 'G' => 24],
            ),
        ];
    }

    /** @return list<string> */
    private function headings(): array
    {
        return ['nik', ...array_map(
            static fn (int $i) => 'layer_'.$i,
            range(1, self::SAMPLE_LAYERS),
        )];
    }

    /**
     * Two example rows, built from chains that actually exist so the file is
     * uploadable as it stands. With none configured, the shape is shown with
     * placeholder text instead of inventing NIKs that would fail on upload.
     *
     * @return list<list<string>>
     */
    private function samples(): array
    {
        $rows = ApprovalSuperior::query()->limit(2)->get()
            ->map(function (ApprovalSuperior $row) {
                $layers = array_slice($row->approverIds(), 0, self::SAMPLE_LAYERS);

                return [
                    (string) $row->employee_id,
                    ...array_pad($layers, self::SAMPLE_LAYERS, ''),
                ];
            })
            ->all();

        return $rows !== []
            ? $rows
            : [['(employee NIK)', '(first approver NIK)', '(second approver NIK)', '', '', '']];
    }

    /**
     * Every chain set by hand, with the names behind the NIKs.
     *
     * Names are resolved in one guarded query: an unreachable corporate
     * database leaves the ids readable rather than failing the download.
     *
     * @return list<list<string>>
     */
    private function currentLayers(): array
    {
        $rows = ApprovalSuperior::query()->orderBy('employee_id')->get();

        if ($rows->isEmpty()) {
            return [['(no chains have been overridden yet)', '', '', '', '', '', '']];
        }

        $ids = $rows->flatMap(fn (ApprovalSuperior $row) => [$row->employee_id, ...$row->approverIds()])
            ->filter()->unique()->values();

        try {
            $names = Employee::whereIn('employee_id', $ids)->pluck('fullname', 'employee_id');
        } catch (\Throwable) {
            $names = collect();
        }

        return $rows->map(function (ApprovalSuperior $row) use ($names) {
            $layers = $row->approverIds();

            return [
                (string) $row->employee_id,
                (string) ($names[$row->employee_id] ?? ''),
                (string) ($layers[0] ?? ''),
                (string) ($names[$layers[0] ?? ''] ?? ''),
                (string) ($layers[1] ?? ''),
                (string) ($names[$layers[1] ?? ''] ?? ''),
                implode('; ', array_slice($layers, 2)),
            ];
        })->all();
    }
}
