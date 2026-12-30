<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Candidate Approval Request</title>
</head>

<body style="margin:0;padding:20px;background:#f1f5f9;font-family:Arial,sans-serif;color:#243247;font-size:14px;">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0"
        style="background:#ffffff;border:1px solid #dbe3ec;">
        <tr>
            <td style="background:#123354;color:#ffffff;padding:24px;">
                <h1 style="margin:0;font-size:24px;">Workassist ATS</h1>
                <p style="margin:8px 0 0;">Candidate Approval Request</p>
            </td>
        </tr>
        <tr>
            <td style="padding:24px;">
                <p>Dear {{ $readOnly ? 'Team' : $recipient->name }},</p>
                <div style="white-space:pre-wrap;line-height:1.6;">{{ $batch->email_message }}</div>
                <h2 style="font-size:18px;color:#123354;">Job Details</h2>
                <table width="100%" cellpadding="10" cellspacing="0" style="border-collapse:collapse;">
                    @foreach (['job_title' => 'Job Title', 'company_name' => 'Company', 'job_location' => 'Job Location', 'open_positions' => 'Open Positions'] as $key => $label)
                        <tr>
                            <td style="background:#f1f5f9;border:1px solid #dbe3ec;width:180px;">
                                <strong>{{ $label }}</strong></td>
                            <td style="border:1px solid #dbe3ec;">{{ $jobDetails[$key] ?? '—' }}</td>
                        </tr>
                    @endforeach
                    <tr>
                        <td style="background:#f1f5f9;border:1px solid #dbe3ec;"><strong>Total Candidates</strong></td>
                        <td style="border:1px solid #dbe3ec;">{{ $items->count() }}</td>
                    </tr>
                    <tr>
                        <td style="background:#f1f5f9;border:1px solid #dbe3ec;"><strong>Required Approvals</strong>
                        </td>
                        <td style="border:1px solid #dbe3ec;">{{ $batch->required_approval_count }} per candidate</td>
                    </tr>
                    <tr>
                        <td style="background:#f1f5f9;border:1px solid #dbe3ec;"><strong>Validity</strong></td>
                        <td style="border:1px solid #dbe3ec;">{{ $batch->validity_days }} day(s)</td>
                    </tr>
                </table>
                <h3 style="color:#123354;">Job Description</h3>
                <div style="white-space:pre-wrap;line-height:1.6;">{{ $jobDetails['job_description'] ?? '—' }}</div>
                @if (!empty($jobDetails['primary_responsibility']))
                    <h3 style="color:#123354;">Primary Responsibilities</h3>
                    <div style="white-space:pre-wrap;">{{ $jobDetails['primary_responsibility'] }}</div>
                @endif
                @if ($batch->approval_condition_note)
                    <h3 style="color:#123354;">Approval Conditions</h3>
                    <div style="white-space:pre-wrap;">{{ $batch->approval_condition_note }}</div>
                @endif
                <h2 style="font-size:18px;color:#123354;">Candidate Tracker</h2>
                <div style="overflow-x:auto;">
                    <table width="100%" cellpadding="9" cellspacing="0"
                        style="border-collapse:collapse;font-size:12px;">
                        <thead>
                            <tr style="background:#123354;color:#ffffff;">
                                <th align="left">S.No.</th>
                                @foreach ($columns as $column)
                                    <th align="left" style="border:1px solid #38536e;">{{ $column['label'] }}</th>
                                @endforeach
                                <th align="left">
                                    Resume</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($items as $item)
                                <tr style="background:{{ $loop->even ? '#f1f5f9' : '#ffffff' }};">
                                    <td style="border:1px solid #dbe3ec;">{{ $loop->iteration }}</td>
                                    @foreach ($columns as $column)
                                        @php($value = data_get($item->tracker_snapshot, $column['key']))
                                        <td style="border:1px solid #dbe3ec;vertical-align:top;">
                                            {{ $value === null || $value === '' ? '—' : $value }}</td>
                                    @endforeach
                                    <td style="border:1px solid #dbe3ec;">
                                        @if ($readOnly)
                                            CV Attached
                                        @else
                                            <a href="{{ $resumeLinks[$item->id] }}" style="color:#1758a3;">View CV</a>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if (!$readOnly)
                    <p>Candidate resumes are attached to this email. Please use the secure approval page to record your
                        decision for each candidate.</p>
                    <table role="presentation" cellspacing="0" cellpadding="0">
                        <tr>
                            <td bgcolor="#123354" style="border-radius:5px;"><a href="{{ $approvalUrl }}"
                                    style="display:inline-block;padding:15px 24px;color:#ffffff;text-decoration:none;font-weight:bold;">Review
                                    &amp; Approve Candidates</a></td>
                        </tr>
                    </table>
                    <p style="font-size:12px;color:#64748b;">This link is intended for you. Please do not forward it.
                    </p>
                @else
                    <p>Candidate resumes are attached to this email. This email is for information and recruitment
                        coordination. External HR recipients can submit their decisions using their separately received
                        personal approval email.</p>
                @endif
                <p>Regards,<br>Recruitment Team<br>Workassist ATS</p>
            </td>
        </tr>
        <tr>
            <td style="background:#eaf0f6;padding:16px;text-align:center;color:#52647a;font-size:12px;">Powered by
                Workassist ATS | Confidential Recruitment Communication</td>
        </tr>
    </table>
</body>

</html>
