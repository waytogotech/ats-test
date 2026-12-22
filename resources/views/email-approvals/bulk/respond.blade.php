<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="referrer" content="no-referrer">
<meta name="robots" content="noindex,nofollow">
<title>Candidate CV Approval | Workassist ATS</title>
<style>
*{box-sizing:border-box}body{margin:0;padding:24px;background:#f5f7fa;font-family:Arial,sans-serif;color:#253047}.container{max-width:1440px;margin:auto}.header{background:#17365d;color:white;padding:24px;border-radius:10px}.card{background:white;padding:22px;margin-top:16px;border:1px solid #e5e7eb;border-radius:10px}.summary,.job-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin:20px 0}.summary-box{background:white;border-radius:8px;padding:18px;border:1px solid #e5e7eb}.summary-box strong{display:block;font-size:26px;margin-top:8px}.muted{color:#64748b;font-size:13px}.job-grid strong{display:block;margin-top:8px;overflow-wrap:anywhere}.description{white-space:pre-wrap;overflow-wrap:anywhere;line-height:1.6}.tracker{max-height:520px;overflow:auto;border:1px solid #e2e8f0;border-radius:8px}table{border-collapse:separate;border-spacing:0;width:100%;font-size:14px}th,td{padding:12px;text-align:left;border-bottom:1px solid #e2e8f0;vertical-align:top;min-width:145px;max-width:320px;overflow-wrap:anywhere}th{position:sticky;top:0;background:#17365d;color:white;z-index:2;white-space:nowrap}th:first-child,td:first-child{position:sticky;left:0;min-width:55px;width:55px}td:first-child{background:white;z-index:1}th:first-child{z-index:3}td.action-cell{min-width:290px}.badge{display:inline-block;padding:7px 12px;border-radius:5px;font-size:13px;text-transform:capitalize}.approved{background:#dcfce7;color:#166534}.rejected{background:#fee2e2;color:#991b1b}.pending{background:#fef3c7;color:#92400e}a{color:#17365d;font-weight:bold}textarea{width:100%;padding:10px;border:1px solid #cbd5e1;border-radius:6px;min-height:65px;resize:vertical;font-family:inherit}.actions{display:flex;gap:8px;margin-top:8px}button{border:0;border-radius:6px;color:white;padding:10px 16px;cursor:pointer;font-size:14px}.approve-btn{background:#15803d}.reject-btn{background:#dc2626}.error{background:#fee2e2;color:#991b1b;padding:14px;margin-top:15px;border-radius:6px}footer{text-align:center;color:#64748b;padding:25px;font-size:12px}@media(max-width:700px){body{padding:10px}.card{padding:14px}.summary,.job-grid{grid-template-columns:repeat(2,minmax(0,1fr))}.tracker{max-height:65vh}}
</style>
</head>
<body>
@php
    $tracker = app(\App\Services\Approval\BulkEmailApprovalTrackerService::class);
    $fieldMaster = collect($tracker->fieldMaster())->keyBy('key');
    $selectedFields = $tracker->normalizeSelectedFields($batch->selected_fields);
    $job = $batch->job_snapshot ?? [];
@endphp
<div class="container">
<div class="header"><h2 style="margin:0">Workassist ATS</h2><p>Candidate CV Approval</p></div>
<div class="card">
<h3>Dear {{ $recipient->name }},</h3>
<p class="description">{{ $batch->email_message }}</p>
@if($batch->approval_condition_note)<p><strong>Approval Condition:</strong> {{ $batch->approval_condition_note }}</p>@endif
<p class="muted">Link valid until: {{ $recipient->token_expires_at?->timezone('Asia/Kolkata')->format('d M Y, h:i A') }} IST</p>
</div>
<div class="card">
<h3>Job Details</h3>
<div class="job-grid">
<div><span class="muted">Job Title</span><strong>{{ $job['job_title'] ?? '—' }}</strong></div>
<div><span class="muted">Company</span><strong>{{ $job['company_name'] ?? '—' }}</strong></div>
<div><span class="muted">Location</span><strong>{{ $job['job_location'] ?? '—' }}</strong></div>
<div><span class="muted">Open Positions</span><strong>{{ $job['open_positions'] ?? '—' }}</strong></div>
</div>
<h4>Job Description</h4><div class="description">{{ $job['job_description'] ?? '—' }}</div>
@if(!empty($job['primary_responsibility']))<h4>Primary Responsibilities</h4><div class="description">{{ $job['primary_responsibility'] }}</div>@endif
</div>
@if($errors->any())<div class="error">@foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif
<div class="summary">
<div class="summary-box">Total Candidates<strong>{{ $summary['total_candidates'] }}</strong></div>
<div class="summary-box">Approved<strong style="color:#15803d">{{ $summary['approved'] }}</strong></div>
<div class="summary-box">Rejected<strong style="color:#dc2626">{{ $summary['rejected'] }}</strong></div>
<div class="summary-box">Pending<strong style="color:#b45309">{{ $summary['pending'] }}</strong></div>
</div>
<div class="card">
<h3>Candidate Tracker</h3><p class="muted">Scroll horizontally to view all selected fields and vertically to view more candidates.</p>
<div class="tracker" tabindex="0" role="region" aria-label="Candidate tracker">
<table><thead><tr><th scope="col">S.No.</th>
@foreach($selectedFields as $field)<th scope="col">{{ $fieldMaster->get($field)['label'] ?? $field }}</th>@endforeach
<th scope="col">Resume</th><th scope="col">Your Response</th><th scope="col">Remarks &amp; Action</th></tr></thead>
<tbody>
@forelse($items as $item)
<tr><td>{{ $loop->iteration }}</td>
@foreach($selectedFields as $field)
@php $value = data_get($item->tracker_snapshot, $field); @endphp
<td>{{ $value === null || $value === '' ? '—' : (is_array($value) ? implode(', ', array_filter($value, 'is_scalar')) : $value) }}</td>
@endforeach
<td>@if($item->resume_url && !in_array($item->status, ['skipped','expired'], true))
<a href="{{ route('bulk-email-approvals.resume', ['token'=>$token,'itemId'=>$item->id]) }}" target="_blank" rel="noopener noreferrer">View CV</a>
@else — @endif</td>
<td><span class="badge {{ $item->recipient_response ?? 'pending' }}">{{ ucfirst($item->recipient_response ?? 'Pending') }}</span></td>
<td class="action-cell">
@if($item->can_respond)
<form method="POST" action="{{ route('bulk-email-approvals.submit', ['token'=>$token,'itemId'=>$item->id]) }}">
@csrf
<label for="remarks-{{ $item->id }}">Remarks</label>
<textarea id="remarks-{{ $item->id }}" name="remarks" maxlength="5000" placeholder="Required for rejection"></textarea>
<div class="actions"><button type="submit" name="status" value="approved" class="approve-btn" onclick="return confirm('Approve this candidate?');">Approve</button><button type="submit" name="status" value="rejected" class="reject-btn" onclick="return validateRejection(this);">Reject</button></div>
</form>
@else
<p class="muted">{{ in_array($item->recipient_response,['approved','rejected'],true) ? 'You have already submitted your response.' : 'This candidate is no longer available for approval.' }}</p>
@if($item->recipient_remarks)<p class="description"><strong>Remarks:</strong> {{ $item->recipient_remarks }}</p>@endif
@endif
</td></tr>
@empty
<tr><td colspan="{{ count($selectedFields)+4 }}">No candidates available for approval.</td></tr>
@endforelse
</tbody></table></div></div>
<footer>Secure candidate approval | Workassist ATS</footer>
</div>
<script>
function validateRejection(button){const remarks=button.closest('form').querySelector('[name="remarks"]');if(!remarks.value.trim()){alert('Remarks are required for rejection.');remarks.focus();return false;}return confirm('Reject this candidate?');}
</script>
</body>
</html>
