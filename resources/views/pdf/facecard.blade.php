<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Facecard — {{ $employee->fullname }}</title>
    <style>
        /* Helvetica is one of the PDF core fonts: nothing to parse or embed, so a
           facecard renders ~5x faster than with DejaVu (≈45 ms vs ≈240 ms) and
           weighs a couple of KB. That is what makes a bulk zip of thousands of
           employees practical. It covers Windows-1252 (all of Latin, —, ·, é…);
           every name/designation/unit in the corporate master fits it. Text
           outside that set (CJK, emoji) would print as "?" — the IDP PDF,
           which holds free-typed plan text, keeps DejaVu for that reason. */
        * { font-family: Helvetica, Arial, sans-serif; }
        body { color: #1f2937; font-size: 11px; margin: 0; }
        .header { border-bottom: 2px solid #dc2626; padding-bottom: 10px; margin-bottom: 16px; }
        .header h1 { margin: 0; font-size: 18px; color: #111827; }
        .header .sub { color: #6b7280; font-size: 12px; margin-top: 2px; }
        h2 { font-size: 12px; text-transform: uppercase; letter-spacing: .5px; color: #6b7280;
             border-bottom: 1px solid #e5e7eb; padding-bottom: 4px; margin: 18px 0 8px; }
        table { width: 100%; border-collapse: collapse; }
        .details td { padding: 3px 6px; vertical-align: top; }
        .details .label { color: #9ca3af; width: 28%; }
        .grid td { border: 1px solid #e5e7eb; padding: 6px; }
        .grid th { background: #f9fafb; border: 1px solid #e5e7eb; padding: 6px; text-align: left;
                   font-size: 10px; text-transform: uppercase; color: #6b7280; }
        .muted { color: #9ca3af; }
        .footer { margin-top: 24px; font-size: 9px; color: #9ca3af; text-align: right; }
    </style>
</head>
<body>
    <div class="header">
        <h1>{{ $employee->fullname }}</h1>
        <div class="sub">
            {{ $employee->designation_name ?? '—' }}
            @if($employee->designation_code) ({{ $employee->designation_code }}) @endif
            &middot; {{ $employee->group_company ?? '—' }} &middot; {{ $employee->job_level ?? '—' }}
        </div>
    </div>

    <h2>Employee Details</h2>
    <table class="details">
        <tr><td class="label">Employee ID</td><td>{{ $employee->employee_id }}</td>
            <td class="label">Email</td><td>{{ $employee->email ?? '—' }}</td></tr>
        <tr><td class="label">Company</td><td>{{ $employee->company_name ?? '—' }}</td>
            <td class="label">Unit</td><td>{{ $employee->unit ?? '—' }}</td></tr>
        <tr><td class="label">Employee Type</td><td>{{ $employee->employee_type ?? '—' }}</td>
            <td class="label">Office Area</td><td>{{ $employee->office_area ?? '—' }}</td></tr>
    </table>

    <h2>Competency Assessment</h2>
    @if($competencyAssessments->isEmpty())
        <p class="muted">No competency assessment recorded.</p>
    @else
        <table class="grid">
            {{-- Scored against the proposed grade's Matrix Grade. An assessment
                 made before the matrix carries no fit, only its old matrix grade. --}}
            @php($verdicts = ['recommended' => 'Recommended', 'needDevelopment' => 'Need Development', 'notRecommended' => 'Not Recommended'])
            <thead><tr><th>Period</th>@if($visible['proposed_grade'] ?? false)<th>Proposed Grade</th>@endif<th>Competency Fit</th>@if($visible['priority_dev'] ?? false)<th>Priority</th>@endif</tr></thead>
            <tbody>
            @foreach($competencyAssessments as $a)
                <tr>
                    <td>{{ $a['period'] }}</td>
                    @if($visible['proposed_grade'] ?? false)<td>{{ $a['proposed_grade'] ?? '—' }}</td>@endif
                    <td>
                        @if($a['fit'])
                            {{ $a['fit']['met'] }} / {{ $a['fit']['total'] }} met — {{ $verdicts[$a['fit']['status']] ?? '' }}
                        @else
                            <span class="muted">Old assessment{{ $a['matrix_grade'] ? ' — matrix grade '.$a['matrix_grade'] : '' }}</span>
                        @endif
                    </td>
                    @if($visible['priority_dev'] ?? false)<td>{{ $a['priority_for_development'] ?? '—' }}</td>@endif
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif

    @if($visible['nine_box'] ?? false)
    <h2>Talent Box (Year-on-Year)</h2>
    @if($appraisals->isEmpty())
        <p class="muted">No 9-box mapping recorded.</p>
    @else
        <table class="grid">
            {{-- The corporate grade is its own permission, separate from the
                 9-box mapping: the column is absent, not blank, when withheld. --}}
            <thead><tr><th>Year</th>@if($visible['performance_grade'] ?? false)<th>Grade</th>@endif<th>Potential</th><th>Talent Box</th></tr></thead>
            <tbody>
            @foreach($appraisals as $a)
                <tr>
                    <td>{{ $a->appraisal_year }}</td>
                    @if($visible['performance_grade'] ?? false)<td>{{ $a->grade ?? '—' }}</td>@endif
                    <td>{{ $a->potential ?? '—' }}</td>
                    <td>{{ $a->talent_box ?? '—' }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif
    @endif

    @if(($visible['critical_position'] ?? false) || ($visible['successor_type'] ?? false) || ($visible['successor_position'] ?? false))
    <h2>Succession Summary</h2>
    <table class="details">
        @if($visible['critical_position'] ?? false)<tr><td class="label">Critical Position</td><td>{{ $resultSummary->critical_position ?? '—' }}</td></tr>@endif
        @if($visible['successor_type'] ?? false)<tr><td class="label">Successor Type</td><td>{{ $resultSummary->successor_type ?? '—' }}</td></tr>@endif
        @if($visible['successor_position'] ?? false)<tr><td class="label">Successor to Position</td><td>{{ $resultSummary->successor_to_position ?? '—' }}</td></tr>@endif
    </table>
    @endif

    <div class="footer">Generated {{ now('Asia/Jakarta')->format('d M Y H:i') }} WIB</div>
</body>
</html>
