<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Candidate Approval Request</title>
</head>

<body style="margin:0;padding:24px;background:#f4f6f9;font-family:Arial,sans-serif;color:#202124;">

    <table width="100%" cellspacing="0" cellpadding="0">
        <tr>
            <td align="center">

                <table width="100%" cellspacing="0" cellpadding="24"
                    style="max-width:650px;background:#ffffff;border:1px solid #e5e7eb;border-radius:12px;">

                    <tr>
                        <td>
                            <h2 style="color:#2563eb;margin:0;">Workassist</h2>
                            <hr style="border:0;border-top:1px solid #e5e7eb;margin:24px 0;">

                            <h2>Candidate Approval Request</h2>

                            <p>Dear {{ $data['recipient_name'] }},</p>

                            <p>Please review the following candidate profile and provide your approval.</p>

                            <p style="white-space:pre-line;">{{ $data['message'] }}</p>

                            <table width="100%" cellpadding="12" cellspacing="0"
                                style="background:#f8fafc;border-radius:8px;">

                                <tr>
                                    <td>Candidate Name</td>
                                    <td><strong>{{ $data['candidate_name'] }}</strong></td>
                                </tr>

                                <tr>
                                    <td>Job Title</td>
                                    <td><strong>{{ $data['job_title'] }}</strong></td>
                                </tr>

                                <tr>
                                    <td>Company</td>
                                    <td>{{ $data['company_name'] }}</td>
                                </tr>

                                <tr>
                                    <td>Requested By</td>
                                    <td>{{ $data['requested_by'] }}</td>
                                </tr>

                                <tr>
                                    <td>Pipeline Stage</td>
                                    <td>{{ $data['stage_name'] }}</td>
                                </tr>

                                <tr>
                                    <td>Approval Validity</td>
                                    <td>{{ $data['validity_days'] }} Day(s)</td>
                                </tr>

                                <tr>
                                    <td>Valid Until (IST)</td>
                                    <td>{{ $data['expires_at'] }}</td>
                                </tr>

                            </table>

                            @if (!empty($data['condition_note']))
                                <h4>Approval Condition</h4>
                                <p>{{ $data['condition_note'] }}</p>
                            @endif

                            <div style="margin:20px 0;padding:15px;border:1px solid #e5e7eb;border-radius:8px;">
                                <strong>{{ $data['resume_name'] }}</strong>
                                <br>
                                <small>Candidate CV attached with this email.</small>
                            </div>

                            <table width="100%" cellspacing="10" cellpadding="0">
                                <tr>
                                    <td align="center">
                                        <a href="{{ $data['approve_url'] }}"
                                            style="display:block;background:#15803d;color:#ffffff;padding:14px;text-decoration:none;border-radius:6px;">
                                            Approve CV
                                        </a>
                                    </td>

                                    <td align="center">
                                        <a href="{{ $data['reject_url'] }}"
                                            style="display:block;background:#dc2626;color:#ffffff;padding:14px;text-decoration:none;border-radius:6px;">
                                            Reject CV
                                        </a>
                                    </td>
                                </tr>
                            </table>

                            <p style="font-size:13px;color:#64748b;">
                                This approval link is unique to you and can only be used once.
                                Please respond before the validity period expires.
                            </p>

                            <hr style="border:0;border-top:1px solid #e5e7eb;margin:24px 0;">

                            <p>Regards,<br><strong>Workassist Recruitment Team</strong></p>

                        </td>
                    </tr>

                </table>
            </td>
        </tr>
    </table>

</body>

</html>
