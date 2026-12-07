@php
    /**
     * One employee's development plan for ONE cycle.
     *
     * The dates arrive as the model's array form (ISO 8601), so every one of
     * them goes through fmt() — printing them raw put "2026-01-01T00:00:00Z"
     * on the page. The approval columns mirror the manage screen: a plan is
     * only half the story now that planning and each result are signed off.
     */
    $fmt = fn ($value) => $value ? \Illuminate\Support\Carbon::parse($value)->format('d M Y') : '—';

    /**
     * A moment someone acted, in the reader's clock. Timestamps are stored in
     * UTC (config app.timezone) and arrive as "Y-m-d H:i:s" with no zone, so
     * they are parsed as UTC and shown in WIB — the time an approver actually
     * clicked, not seven hours earlier.
     */
    $fmtTime = fn ($value) => $value
        ? \Illuminate\Support\Carbon::parse($value, 'UTC')->setTimezone('Asia/Jakarta')->format('d M Y H:i').' WIB'
        : null;

    /**
     * Who signed each layer off, and when. Only layers that have acted are
     * listed: a pending layer has no moment to show yet, and the status label
     * beside it already says it is waiting.
     */
    $decisions = function (?array $approval) use ($fmtTime) {
        return collect($approval['steps'] ?? [])
            ->filter(fn ($step) => in_array($step['status'] ?? null, ['approved', 'rejected'], true) && ($step['acted_at'] ?? null))
            ->map(fn ($step) => [
                'label' => 'L'.$step['level'],
                'verb' => $step['status'] === 'approved' ? 'Approved' : 'Rejected',
                'name' => $step['acted_by_name'] ?: ($step['approver_name'] ?? $step['approver_id'] ?? '—'),
                'at' => $fmtTime($step['acted_at']),
                'ok' => $step['status'] === 'approved',
            ])
            ->values()
            ->all();
    };

    /**
     * A URL is one long unbroken string, and dompdf only wraps at spaces — CSS
     * word-break is ignored, so the link ran past the cell and was cut off at
     * the page edge. A zero-width space after each separator, and every 24
     * characters inside a long run, gives the line breaker somewhere to break
     * without changing what the reader sees. The href keeps the real URL.
     */
    $breakable = function (string $text) {
        $zw = "\u{200B}";
        $text = preg_replace('~([/?&=#._-])~u', '$1'.$zw, $text);

        return preg_replace('~([^\s'.$zw.']{24})(?=[^\s'.$zw.'])~u', '$1'.$zw, $text);
    };

    $isUrl = fn (?string $value) => (bool) preg_match('~^https?://\S+$~i', trim((string) $value));

    $planningLabel = [
        'draft' => 'Not submitted',
        'pending' => 'Awaiting approval',
        'approved' => 'Approved',
        'rejected' => 'Rejected',
        'revision' => 'Needs approval again',
    ][$planning['status'] ?? 'draft'] ?? 'Not submitted';

    /**
     * A target is stored as a number plus a unit KEY; print it as the number
     * plus the unit's English label, and trim the decimal's trailing zeros so
     * a target of 3 does not read "3.00".
     */
    $target = function (array $plan) {
        if (($plan['target'] ?? null) === null || $plan['target'] === '') {
            return null;
        }

        $unit = \App\Enums\UnitOfMeasurement::tryFrom((string) ($plan['uom'] ?? ''));
        $amount = rtrim(rtrim(number_format((float) $plan['target'], 2, '.', ','), '0'), '.');

        return trim($amount.' '.($unit?->labelEn() ?? ''));
    };

    /** What was reached, against the target it was filed for. */
    $achieved = function (array $plan) use ($target) {
        if (($plan['achievement'] ?? null) === null || $plan['achievement'] === '') {
            return null;
        }

        $unit = \App\Enums\UnitOfMeasurement::tryFrom((string) ($plan['uom'] ?? ''));
        $amount = rtrim(rtrim(number_format((float) $plan['achievement'], 2, '.', ','), '0'), '.');
        $reached = trim($amount.' '.($unit?->labelEn() ?? ''));

        // With a target beside it the unit is named once, on the target:
        // "10 of 12 Hectare (ha)" rather than repeating it on both numbers.
        return $target($plan)
            ? $amount.' of '.$target($plan)
            : $reached;
    };

    $resultLabel = [
        'locked' => '—',
        'open' => 'Not filed',
        'pending' => 'Awaiting approval',
        'approved' => 'Approved',
        'rejected' => 'Rejected',
    ];
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>IDP — {{ $employee->fullname }}</title>
    <style>
        * { font-family: DejaVu Sans, sans-serif; }
        body { color: #1f2937; font-size: 10px; margin: 0; }
        .header { border-bottom: 2px solid #dc2626; padding-bottom: 10px; margin-bottom: 10px; }
        .header h1 { margin: 0; font-size: 16px; color: #111827; }
        .header .sub { color: #6b7280; font-size: 11px; margin-top: 2px; }
        .cycle { background: #f9fafb; border: 1px solid #e5e7eb; padding: 6px 8px; margin-bottom: 14px; }
        .cycle strong { color: #111827; }
        .cycle .pill { float: right; font-size: 9px; text-transform: uppercase; letter-spacing: .04em; color: #6b7280; }
        h2 { font-size: 12px; color: #111827; margin: 16px 0 6px; }
        h2 small { color: #9ca3af; font-weight: normal; }
        /* Fixed layout: the header's column widths are binding, so one long
           value can never widen its column and push the table off the page. */
        table { width: 100%; border-collapse: collapse; margin-bottom: 6px; table-layout: fixed; }
        th { background: #f9fafb; border: 1px solid #e5e7eb; padding: 5px; text-align: left;
             font-size: 9px; text-transform: uppercase; color: #6b7280; }
        td { border: 1px solid #e5e7eb; padding: 5px; vertical-align: top; }
        .muted { color: #9ca3af; }
        .break { word-wrap: break-word; }
        a.link { color: #2563eb; text-decoration: none; }
        .signoff { margin-top: 4px; font-size: 8.5px; color: #4b5563; line-height: 1.35; }
        .signoff .who { color: #111827; }
        .state { font-size: 9px; text-transform: uppercase; letter-spacing: .03em; }
        .ok { color: #047857; }
        .wait { color: #b45309; }
        .bad { color: #b91c1c; }
        .footer { margin-top: 20px; font-size: 9px; color: #9ca3af; text-align: right; }
    </style>
</head>
<body>
    <div class="header">
        <h1>Individual Development Plan</h1>
        <div class="sub">{{ $employee->fullname }} &middot; {{ $employee->employee_id }}
            &middot; {{ $employee->designation_name ?? '—' }}</div>
    </div>

    {{-- Which cycle this document covers, and where its plan stands. Without
         this two cycles' PDFs are indistinguishable. --}}
    <div class="cycle">
        <span class="pill">{{ $planningLabel }}</span>
        <strong>{{ $planning['package']['name'] ?? 'No active cycle' }}</strong>
        @if(($planning['package']['start_date'] ?? null))
            <span class="muted">
                &middot; {{ $fmt($planning['package']['start_date']) }} –
                {{ $planning['package']['end_date'] ? $fmt($planning['package']['end_date']) : '…' }}
            </span>
        @endif
        {{-- Who approved the plan set, and when. The planning approval covers
             the whole set, so it is stated once here rather than per row. --}}
        @php $planDecisions = $decisions($planning['approval'] ?? null); @endphp
        @if(count($planDecisions))
            <div class="signoff">
                @foreach($planDecisions as $d)
                    <span class="{{ $d['ok'] ? 'ok' : 'bad' }}">{{ $d['label'] }} {{ $d['verb'] }}</span>
                    &middot; <span class="who">{{ $d['name'] }}</span> &middot; {{ $d['at'] }}
                    @unless($loop->last)<br>@endunless
                @endforeach
            </div>
        @endif
    </div>

    @foreach($developmentModels as $model)
        <h2>{{ $model['name'] }} <small>({{ $model['percentage'] }}%)</small></h2>
        @if(count($model['plans']) === 0)
            <p class="muted">No plans for this model.</p>
        @else
            <table>
                <thead>
                    <tr>
                        <th style="width:20%">Competency</th>
                        <th style="width:20%">Program</th>
                        <th style="width:16%">Expected Outcome</th>
                        <th style="width:14%">Timeframe</th>
                        <th style="width:10%">Planning</th>
                        <th style="width:20%">Result</th>
                    </tr>
                </thead>
                <tbody>
                @foreach($model['plans'] as $plan)
                    @php
                        $stage = $plan['stage'] ?? null;
                        $result = $stage['result'] ?? null;
                        $resultState = $result['status'] ?? 'locked';
                    @endphp
                    <tr>
                        <td>{{ $plan['competency_name'] }}<br><span class="muted">{{ $plan['competency_type'] }}</span></td>
                        <td>{{ $plan['development_program'] }}
                            @if($plan['review_tools'])
                                <br><span class="muted">{{ $plan['review_tools'] }}</span>
                            @endif
                        </td>
                        <td>
                            {!! $plan['expected_outcome'] ? nl2br(e($plan['expected_outcome'])) : '—' !!}
                            @if($target($plan))
                                <br><span class="muted">Target: {{ $target($plan) }}</span>
                            @endif
                        </td>
                        <td>{{ $fmt($plan['time_frame_start']) }} –<br>{{ $fmt($plan['time_frame_end']) }}</td>
                        <td class="state {{ ($stage['planning_approved'] ?? false) ? 'ok' : 'wait' }}">
                            {{ ($stage['planning_approved'] ?? false) ? 'Approved' : 'Not approved' }}
                            {{-- When it was signed off, so this column reads like the
                                 result one beside it rather than a bare "APPROVED". --}}
                            @if($stage['planning_approved_at'] ?? null)
                                <br>{{ $fmtTime($stage['planning_approved_at']) }}
                            @endif
                        </td>
                        <td>
                            <span class="state {{ $resultState === 'approved' ? 'ok' : ($resultState === 'rejected' ? 'bad' : 'wait') }}">
                                {{ $resultLabel[$resultState] ?? '—' }}
                            </span>
                            @if($plan['realization_date'])
                                <br>{{ $fmt($plan['realization_date']) }}
                            @endif
                            @if($achieved($plan))
                                <br><strong>{{ $achieved($plan) }}</strong>
                            @endif
                            @if($plan['result_evidence'])
                                <br>
                                @if($isUrl($plan['result_evidence']))
                                    <a class="link break" href="{{ trim($plan['result_evidence']) }}">{{ $breakable(trim($plan['result_evidence'])) }}</a>
                                @else
                                    <span class="muted break">{{ $breakable($plan['result_evidence']) }}</span>
                                @endif
                            @endif
                            {{-- Who signed the result off, layer by layer, and when. --}}
                            @php $resultDecisions = $decisions($result['approval'] ?? null); @endphp
                            @if(count($resultDecisions))
                                <div class="signoff">
                                    @foreach($resultDecisions as $d)
                                        <span class="{{ $d['ok'] ? 'ok' : 'bad' }}">{{ $d['label'] }} {{ $d['verb'] }}</span>
                                        &middot; <span class="who">{{ $d['name'] }}</span><br>{{ $d['at'] }}
                    @unless($loop->last)<br>@endunless
                                    @endforeach
                                </div>
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endif
    @endforeach

    <div class="footer">Generated {{ now('Asia/Jakarta')->format('d M Y H:i') }} WIB</div>
</body>
</html>
