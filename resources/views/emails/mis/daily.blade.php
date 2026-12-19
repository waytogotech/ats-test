@component('mail::message')

# ATS Daily MIS

**Report Date:** {{ \Carbon\Carbon::parse($report['report_date'] ?? now()->subDay())->format('d M Y') }}

@if(!empty($report['from_datetime']) && !empty($report['to_datetime']))
**Reporting Window:** {{ $report['from_datetime'] }} to {{ $report['to_datetime'] }}
@endif

@if(!empty($report['generated_at']))
**Generated At:** {{ $report['generated_at'] }}
@endif

---

## Executive Summary

@php
    $summary = $report['summary'] ?? [];
@endphp

@component('mail::table')
| Metric | Count |
|:--|--:|
| Users Added | {{ $summary['users_added'] ?? 0 }} |
| Jobs Created | {{ $summary['jobs_created'] ?? 0 }} |
| Jobs Approved | {{ $summary['jobs_approved'] ?? 0 }} |
| Jobs Rejected | {{ $summary['jobs_rejected'] ?? 0 }} |
| Candidates Created | {{ $summary['candidates_created'] ?? 0 }} |
| Candidates Sourced | {{ $summary['candidates_sourced'] ?? 0 }} |
| CV Approval Requested | {{ $summary['cv_approval_requested'] ?? 0 }} |
| CV Approved | {{ $summary['cv_approved'] ?? 0 }} |
| CV Rejected | {{ $summary['cv_rejected'] ?? 0 }} |
| Applications Received | {{ $summary['applications_received'] ?? 0 }} |
| Pipeline Stage Movements | {{ $summary['pipeline_stage_movements'] ?? 0 }} |
| Interviews Scheduled | {{ $summary['interviews_scheduled'] ?? 0 }} |
| Interviews Completed | {{ $summary['interviews_completed'] ?? 0 }} |
| Offers Created | {{ $summary['offers_created'] ?? 0 }} |
| Offers Sent | {{ $summary['offers_sent'] ?? 0 }} |
| Offers Accepted | {{ $summary['offers_accepted'] ?? 0 }} |
| Resume Candidates Saved | {{ $summary['resume_candidates_saved'] ?? 0 }} |
| Companies Created | {{ $summary['companies_created'] ?? 0 }} |
| Corphive Jobs Created | {{ $summary['corphive_jobs_created'] ?? 0 }} |
@endcomponent

@if(!empty($report['modules']['users']))
## Users

@component('mail::table')
| Metric | Count |
|:--|--:|
@foreach($report['modules']['users'] as $key => $value)
@if(is_numeric($value))
| {{ \Illuminate\Support\Str::headline($key) }} | {{ $value }} |
@endif
@endforeach
@endcomponent
@endif

@if(!empty($report['modules']['jobs']))
## Jobs

@component('mail::table')
| Metric | Count |
|:--|--:|
@foreach($report['modules']['jobs'] as $key => $value)
@if(is_numeric($value))
| {{ \Illuminate\Support\Str::headline($key) }} | {{ $value }} |
@endif
@endforeach
@endcomponent
@endif

@if(!empty($report['modules']['job_approvals']))
## Job Approvals

@component('mail::table')
| Metric | Count |
|:--|--:|
@foreach($report['modules']['job_approvals'] as $key => $value)
@if(is_numeric($value))
| {{ \Illuminate\Support\Str::headline($key) }} | {{ $value }} |
@endif
@endforeach
@endcomponent
@endif

@if(!empty($report['modules']['candidates']))
## Candidates

@component('mail::table')
| Metric | Count |
|:--|--:|
@foreach($report['modules']['candidates'] as $key => $value)
@if(is_numeric($value))
| {{ \Illuminate\Support\Str::headline($key) }} | {{ $value }} |
@endif
@endforeach
@endcomponent
@endif

@if(!empty($report['modules']['cv_approvals']))
## CV Approvals

@component('mail::table')
| Metric | Count |
|:--|--:|
@foreach($report['modules']['cv_approvals'] as $key => $value)
@if(is_numeric($value))
| {{ \Illuminate\Support\Str::headline($key) }} | {{ $value }} |
@endif
@endforeach
@endcomponent
@endif

@if(!empty($report['modules']['applications']))
## Applications

@component('mail::table')
| Metric | Value |
|:--|--:|
@foreach($report['modules']['applications'] as $key => $value)
@if(is_numeric($value) || is_string($value))
| {{ \Illuminate\Support\Str::headline($key) }} | {{ $value }} |
@endif
@endforeach
@endcomponent
@endif

@if(!empty($report['modules']['pipeline']))
## Pipeline

@component('mail::table')
| Metric | Count |
|:--|--:|
@foreach($report['modules']['pipeline'] as $key => $value)
@if(is_numeric($value))
| {{ \Illuminate\Support\Str::headline($key) }} | {{ $value }} |
@endif
@endforeach
@endcomponent
@endif

@if(!empty($report['modules']['interviews']))
## Interviews

@component('mail::table')
| Metric | Count |
|:--|--:|
@foreach($report['modules']['interviews'] as $key => $value)
@if(is_numeric($value))
| {{ \Illuminate\Support\Str::headline($key) }} | {{ $value }} |
@endif
@endforeach
@endcomponent
@endif

@if(!empty($report['modules']['offers']))
## Offers

@component('mail::table')
| Metric | Count |
|:--|--:|
@foreach($report['modules']['offers'] as $key => $value)
@if(is_numeric($value))
| {{ \Illuminate\Support\Str::headline($key) }} | {{ $value }} |
@endif
@endforeach
@endcomponent
@endif

@if(!empty($report['modules']['resume_import']))
## Resume Import

@component('mail::table')
| Metric | Count |
|:--|--:|
@foreach($report['modules']['resume_import'] as $key => $value)
@if(is_numeric($value))
| {{ \Illuminate\Support\Str::headline($key) }} | {{ $value }} |
@endif
@endforeach
@endcomponent
@endif

@if(!empty($report['modules']['companies']))
## Companies

@component('mail::table')
| Metric | Count |
|:--|--:|
@foreach($report['modules']['companies'] as $key => $value)
@if(is_numeric($value))
| {{ \Illuminate\Support\Str::headline($key) }} | {{ $value }} |
@endif
@endforeach
@endcomponent
@endif

@if(!empty($report['modules']['corphive']))
## Corphive

@component('mail::table')
| Metric | Count |
|:--|--:|
@foreach($report['modules']['corphive'] as $key => $value)
@if(is_numeric($value))
| {{ \Illuminate\Support\Str::headline($key) }} | {{ $value }} |
@endif
@endforeach
@endcomponent
@endif

---

This is an automated daily ATS MIS report.

Thanks,<br>
{{ config('app.name') }}

@endcomponent
