<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title>Approval Response</title>
</head>

<body style="background:#f4f6f9;font-family:Arial;padding:24px">
    <main style="max-width:600px;margin:40px auto;background:white;padding:32px;border-radius:12px;text-align:center">
        <h2 style="color:{{ $success ? '#15803d' : '#b91c1c' }}">
            {{ $success ? 'Thank you for your response!' : 'Unable to accept response' }}</h2>
        <p>{{ $message }}</p>
        @if ($success)
            <strong>{{ $status === 'approved' ? 'CV Approved' : 'CV Rejected' }}</strong>
        @endif
        <hr>
        <p>You may now safely close this browser tab.</p><button onclick="window.close()">Close Tab</button>
        <p style="color:#2563eb">Workassist</p>
    </main>
</body>

</html>
