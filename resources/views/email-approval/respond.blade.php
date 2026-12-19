<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title>Candidate Approval</title>
</head>

<body style="background:#f4f6f9;font-family:Arial;padding:24px">
    <main style="max-width:600px;margin:40px auto;background:white;padding:32px;border-radius:12px">
        <h2 style="color:#2563eb">Workassist</h2>
        <h2>Confirm {{ $action === 'approved' ? 'Approval' : 'Rejection' }}</h2>
        <p>Dear {{ $recipient->name }}, please confirm your response.</p>
        <form method="POST" action="{{ route('email-approval.submit', ['token' => $token]) }}">@csrf<input type="hidden"
                name="status" value="{{ $action }}"><label for="remarks">Remarks</label>
            <textarea id="remarks" name="remarks" maxlength="4000" style="display:block;width:100%;height:100px;margin:12px 0"
                @if ($action === 'rejected') required @endif>{{ old('remarks') }}</textarea>
            @error('remarks')
                <p>{{ $message }}</p>
            @enderror
            <button style="padding:12px;background:#2563eb;color:white;border:0;border-radius:6px">Confirm
                response</button>
        </form>
    </main>
</body>

</html>
