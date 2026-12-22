<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1">

    <meta name="referrer" content="no-referrer">

    <meta name="robots" content="noindex,nofollow">

    <title>Approval Response | Workassist ATS</title>

    <style>
        body {
            margin: 0;
            padding: 20px;
            background: #f5f7fa;
            font-family: Arial, sans-serif;
            color: #253047;
        }

        .card {
            max-width: 550px;
            margin: 70px auto;
            padding: 35px;
            background: white;
            border: 1px solid #e5e7eb;
            border-radius: 12px;
            text-align: center;
        }

        .success {
            color: #15803d;
        }

        .error {
            color: #dc2626;
        }

        .button {
            display: inline-block;
            background: #17365d;
            color: white;
            text-decoration: none;
            padding: 14px 24px;
            border-radius: 6px;
            margin-top: 20px;
        }

        .muted {
            color: #64748b;
            font-size: 13px;
        }
    </style>

</head>

<body>

    <div class="card">

        <h2>Workassist ATS</h2>

        @if ($success)
            <h1 class="success">
                Response Submitted
            </h1>
        @else
            <h1 class="error">
                Response Not Submitted
            </h1>
        @endif

        <p>{{ $message }}</p>

        @if ($success && $item)
            <p>

                <strong>Candidate:</strong>

                {{ data_get($item->tracker_snapshot, 'full_name', 'Candidate') }}

            </p>

            <p>

                <strong>Your Response:</strong>

                {{ ucfirst($responseStatus) }}

            </p>
        @endif

        <a class="button"
            href="{{ route('bulk-email-approvals.respond', ['token' => $token]) }}">

            Back to Candidate List

        </a>

        <p class="muted" style="margin-top:25px;">

            Secure approval response |
            Workassist ATS

        </p>

    </div>

</body>

</html>
