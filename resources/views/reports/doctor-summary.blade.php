<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <title>{{ $title }} - {{ $patient->full_name }}</title>
    <style>
        * { box-sizing: border-box; }
        body { font-family: "DejaVu Sans", sans-serif; font-size: 10.5px; color: #1f2937; margin: 0; }
        h1 { font-size: 18px; margin: 0 0 2px; color: #0f4c81; }
        h2 { font-size: 12px; margin: 16px 0 6px; padding-bottom: 3px; border-bottom: 1.5px solid #0f4c81; color: #0f4c81; }
        .header { border-bottom: 2px solid #0f4c81; padding-bottom: 8px; margin-bottom: 10px; }
        .muted { color: #6b7280; font-size: 9.5px; }
        .grid { width: 100%; border-collapse: collapse; }
        .grid td, .grid th { border: 1px solid #d1d5db; padding: 4px 6px; text-align: left; vertical-align: top; }
        .grid th { background: #eef4fa; font-weight: bold; }
        .kv td { border: none; padding: 2px 6px 2px 0; }
        .kv td.k { color: #6b7280; width: 120px; }
        .badge { display: inline-block; padding: 1px 5px; border-radius: 6px; font-size: 8.5px; border: 1px solid #9ca3af; }
        .badge-family { background: #fef3c7; border-color: #d97706; }
        .badge-verified { background: #d1fae5; border-color: #059669; }
        .badge-flag { background: #fee2e2; border-color: #dc2626; }
        .disclaimer { margin-top: 18px; padding: 8px; border: 1px solid #d97706; background: #fffbeb; font-size: 9px; color: #78350f; }
        .sources { font-size: 8.5px; color: #4b5563; word-wrap: break-word; }
        .section-empty { color: #6b7280; font-style: italic; }
        ul { margin: 4px 0 0 16px; padding: 0; }
        li { margin-bottom: 3px; }
        .page-break { page-break-inside: avoid; }
    </style>
</head>
<body>
    <div class="header">
        <h1>{{ $title }}</h1>
        <div class="muted">
            {{ __('api.labels.generated_at') }}: {{ $generated_at }} ({{ $timezone }})
            @if($date_from || $date_to)
                &nbsp;|&nbsp; {{ __('api.labels.date_range') }}: {{ $date_from ?? '...' }} — {{ $date_to ?? '...' }}
            @endif
        </div>
    </div>

    <h2>1. {{ __('Patient profile') }}</h2>
    <table class="kv">
        <tr><td class="k">Name</td><td>{{ $patient->full_name }} ({{ $patient->patient_code }})</td></tr>
        <tr><td class="k">Date of birth / Age</td><td>{{ $patient->date_of_birth?->toDateString() ?? '-' }} @if($age !== null) ({{ $age }} yrs) @endif</td></tr>
        <tr><td class="k">Gender / Blood group</td><td>{{ ucfirst($patient->gender) }} / {{ $patient->blood_group ?? '-' }}</td></tr>
        <tr><td class="k">Identity</td><td>{{ $patient->identity_type ?? 'ID' }}: {{ $patient->identity_number_masked ?? '-' }}</td></tr>
        <tr><td class="k">Height / Weight</td><td>{{ $patient->height_cm ?? '-' }} cm / {{ $patient->weight_kg ?? '-' }} kg</td></tr>
        <tr><td class="k">Preferred hospital</td><td>{{ $patient->preferredHospital?->name ?? '-' }}</td></tr>
        <tr><td class="k">Preferred clinic</td><td>{{ $patient->preferredClinic?->name ?? '-' }}</td></tr>
        <tr><td class="k">Known allergies (profile)</td><td>{{ $patient->known_allergies ?: '-' }}</td></tr>
        <tr><td class="k">Emergency contacts</td><td>
            @forelse($patient->contacts as $c)
                {{ $c->name }} ({{ $c->relationship ?? 'contact' }}, {{ $c->phone ?? '-' }})@if(!$loop->last); @endif
            @empty - @endforelse
        </td></tr>
    </table>

    <h2>2. Medical conditions</h2>
    @if($conditions->isEmpty())
        <div class="section-empty">None recorded.</div>
    @else
        <table class="grid">
            <tr><th>Condition</th><th>Diagnosed</th><th>Status</th><th>Source</th><th>Verification</th></tr>
            @foreach($conditions as $c)
                <tr>
                    <td>{{ $c->condition_name }} @if($c->condition_code) ({{ $c->condition_code }}) @endif</td>
                    <td>{{ $c->diagnosed_date?->toDateString() ?? '-' }}</td>
                    <td>{{ ucfirst($c->status) }}</td>
                    <td><span class="badge {{ $c->source === 'family' ? 'badge-family' : '' }}">{{ ucfirst($c->source) }}</span></td>
                    <td><span class="badge {{ $c->verification_status === 'verified' ? 'badge-verified' : '' }}">{{ ucfirst($c->verification_status) }}</span></td>
                </tr>
            @endforeach
        </table>
    @endif

    <h2>3. Known allergies</h2>
    @if($allergies->isEmpty())
        <div class="section-empty">None recorded.</div>
    @else
        <table class="grid">
            <tr><th>Allergen</th><th>Category</th><th>Reaction</th><th>Severity</th><th>Verification</th></tr>
            @foreach($allergies as $a)
                <tr>
                    <td>{{ $a->allergen }}</td>
                    <td>{{ ucfirst($a->category) }}</td>
                    <td>{{ $a->reaction ?? '-' }}</td>
                    <td>{{ ucfirst(str_replace('_', ' ', $a->severity)) }}</td>
                    <td>{{ ucfirst($a->verification_status) }}</td>
                </tr>
            @endforeach
        </table>
    @endif

    <h2>4. Current medications</h2>
    @if($current_medications->isEmpty())
        <div class="section-empty">None recorded.</div>
    @else
        <table class="grid">
            <tr><th>Medication</th><th>Dosage</th><th>Route / Frequency</th><th>Timing</th><th>Since</th><th>Prescriber</th></tr>
            @foreach($current_medications as $m)
                <tr>
                    <td>{{ $m->medication_name }} @if($m->strength) {{ $m->strength }} @endif</td>
                    <td>{{ $m->current_dosage }} {{ $m->unit }}</td>
                    <td>{{ $m->route ?? '-' }} / {{ $m->frequency ?? '-' }}</td>
                    <td>{{ $m->before_after_food === 'none' ? '-' : ucfirst($m->before_after_food).' food' }}</td>
                    <td>{{ $m->start_date?->toDateString() ?? '-' }}</td>
                    <td>{{ $m->prescriber_name ?? '-' }}</td>
                </tr>
            @endforeach
        </table>
    @endif

    <h2>5. Medication changes</h2>
    @if($medication_changes->isEmpty())
        <div class="section-empty">None recorded in this period.</div>
    @else
        <table class="grid">
            <tr><th>Effective date</th><th>Medication</th><th>Change</th><th>Previous → New</th><th>Reason</th></tr>
            @foreach($medication_changes as $h)
                @php
                    $prev = $h->previous_values ?? [];
                    $new = $h->new_values ?? [];
                @endphp
                <tr>
                    <td>{{ $h->effective_date?->toDateString() }}</td>
                    <td>{{ $h->medication?->medication_name ?? '-' }}</td>
                    <td>{{ str_replace('_', ' ', ucfirst($h->change_type)) }}</td>
                    <td>{{ ($prev['dosage'] ?? '-').' '.($prev['unit'] ?? '') }} → {{ ($new['dosage'] ?? '-').' '.($new['unit'] ?? '') }}</td>
                    <td>{{ $h->reason ?? '-' }}</td>
                </tr>
            @endforeach
        </table>
    @endif

    <h2>6. Recent laboratory results</h2>
    @if($lab_results->isEmpty())
        <div class="section-empty">None recorded.</div>
    @else
        <table class="grid">
            <tr><th>Date</th><th>Laboratory</th><th>Parameter</th><th>Result</th><th>Reference range</th><th>Flag</th></tr>
            @foreach($lab_results as $r)
                <tr>
                    <td>{{ $r->test_date?->toDateString() }}</td>
                    <td>{{ $r->report?->laboratory_name ?? '-' }}</td>
                    <td>{{ $r->parameter_name }}</td>
                    <td>{{ $r->result_value }} {{ $r->unit }}</td>
                    <td>{{ $r->reference_range_text ?? '-' }}</td>
                    <td>@if($r->flag !== 'unknown')<span class="badge {{ in_array($r->flag, ['high','low','abnormal']) ? 'badge-flag' : '' }}">{{ ucfirst($r->flag) }}</span>@else - @endif</td>
                </tr>
            @endforeach
        </table>
    @endif

    <h2>7. Vital signs</h2>
    @if($vital_signs->isEmpty())
        <div class="section-empty">None recorded.</div>
    @else
        <table class="grid">
            <tr><th>Measured at</th><th>BP</th><th>HR</th><th>Glucose</th><th>Weight</th><th>Temp</th><th>SpO2</th><th>Flags</th></tr>
            @foreach($vital_signs as $v)
                <tr>
                    <td>{{ $v->measured_at?->format('Y-m-d H:i') }}</td>
                    <td>{{ $v->systolic && $v->diastolic ? $v->systolic.'/'.$v->diastolic : '-' }}</td>
                    <td>{{ $v->heart_rate ?? '-' }}</td>
                    <td>{{ $v->blood_glucose ? $v->blood_glucose.' '.$v->blood_glucose_context : '-' }}</td>
                    <td>{{ $v->weight_kg ? $v->weight_kg.' kg' : '-' }}</td>
                    <td>{{ $v->temperature_c ? $v->temperature_c.' C' : '-' }}</td>
                    <td>{{ $v->spo2 ? $v->spo2.'%' : '-' }}</td>
                    <td>{{ $v->abnormal_flags ? collect($v->abnormal_flags)->pluck('metric')->implode(', ') : '-' }}</td>
                </tr>
            @endforeach
        </table>
    @endif

    <h2>8. Recent appointments</h2>
    @if($appointments->isEmpty())
        <div class="section-empty">None recorded.</div>
    @else
        <table class="grid">
            <tr><th>Date</th><th>Title</th><th>Type</th><th>Hospital / Clinic</th><th>Doctor</th><th>Status</th></tr>
            @foreach($appointments as $a)
                <tr>
                    <td>{{ $a->appointment_date?->toDateString() }} {{ $a->start_time ? substr($a->start_time, 0, 5) : '' }}</td>
                    <td>{{ $a->title }}</td>
                    <td>{{ str_replace('_', ' ', ucfirst($a->appointment_type)) }}</td>
                    <td>{{ $a->hospital?->name ?? $a->clinic?->name ?? '-' }}</td>
                    <td>{{ $a->doctor?->name ?? $a->doctor_name ?? '-' }}</td>
                    <td>{{ ucfirst($a->status) }}</td>
                </tr>
            @endforeach
        </table>
    @endif

    <h2>9. Hospital admissions</h2>
    @if($admissions->isEmpty())
        <div class="section-empty">None recorded.</div>
    @else
        <table class="grid">
            <tr><th>Admission</th><th>Discharge</th><th>Hospital</th><th>Reason / Diagnosis</th></tr>
            @foreach($admissions as $ad)
                <tr>
                    <td>{{ $ad->admission_date?->toDateString() }}</td>
                    <td>{{ $ad->discharge_date?->toDateString() ?? '-' }}</td>
                    <td>{{ $ad->hospital?->name ?? '-' }}</td>
                    <td>{{ $ad->reason }} @if($ad->diagnosis) — {{ $ad->diagnosis }} @endif</td>
                </tr>
            @endforeach
        </table>
    @endif

    <h2>10. Recent consultation notes</h2>
    @if($consultations->isEmpty())
        <div class="section-empty">None recorded.</div>
    @else
        @foreach($consultations as $c)
            <div class="page-break" style="margin-bottom: 8px;">
                <strong>{{ $c->consultation_date?->toDateString() }}</strong>
                — {{ $c->doctor_name ?? $c->doctor?->name ?? 'Doctor' }}
                @if($c->hospital || $c->clinic), {{ $c->hospital?->name ?? $c->clinic?->name }} @endif
                @if($c->department), {{ $c->department }} @endif
                <div>Symptoms: {{ $c->symptoms ?? '-' }}</div>
                <div>Diagnosis documented: {{ $c->diagnosis ?? '-' }}</div>
                <div>Treatment instructions: {{ $c->treatment_instructions ?? '-' }}</div>
                <div>Medication changes: {{ $c->medication_changes ?? '-' }}</div>
                <div>Follow-up: {{ $c->follow_up_recommendations ?? '-' }}</div>
            </div>
        @endforeach
    @endif

    <h2>11. Questions for the doctor</h2>
    @if(empty($questions))
        <div class="section-empty">No questions added.</div>
    @else
        <ul>
            @foreach($questions as $q)
                <li>{{ $q }}</li>
            @endforeach
        </ul>
    @endif

    <h2>12. {{ __('api.labels.source_references') }}</h2>
    <div class="sources">
        @forelse($sources as $s)
            [{{ $s['type'] }}] {{ $s['reference'] }} {{ $s['label'] ? '— '.$s['label'] : '' }}@if(!$loop->last); @endif
        @empty
            No source records in this period.
        @endforelse
    </div>

    <div class="disclaimer">
        <strong>Disclaimer:</strong> {{ $disclaimer }}
        <br>{{ __('api.labels.ai_disclaimer') }}
    </div>
</body>
</html>
