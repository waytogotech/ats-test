<h2 style="margin:0 0 20px; color:#333333;">
    Welcome to Workassist ATS
</h2>

<p style="font-size:15px; line-height:24px; color:#555555;">
    Hi {{ $fullName ?: $user->first_name }},
</p>

<p style="font-size:15px; line-height:24px; color:#555555;">
    Your Workassist ATS account has been created successfully.
    Please use the credentials below to log in to your account.
</p>

<table
    width="100%"
    cellpadding="0"
    cellspacing="0"
    style="margin:25px 0; background:#f7f7f7; border-radius:6px;"
>
    <tr>
        <td style="padding:20px;">
            <p style="margin:0 0 12px; font-size:14px; color:#555555;">
                <strong>Email:</strong>
                {{ $user->email }}
            </p>

            <p style="margin:0; font-size:14px; color:#555555;">
                <strong>Temporary Password:</strong>
                {{ $plainPassword }}
            </p>
        </td>
    </tr>
</table>

<p style="text-align:center; margin:30px 0;">
    <a
        href="{{ $loginUrl }}"
        target="_blank"
        style="
            display:inline-block;
            background:#1dbf73;
            color:#ffffff;
            text-decoration:none;
            padding:12px 30px;
            border-radius:5px;
            font-size:15px;
            font-weight:600;
        "
    >
        Login to Workassist ATS
    </a>
</p>

<p style="font-size:14px; line-height:22px; color:#777777;">
    For security reasons, we recommend changing your password after your first login.
</p>

<p style="font-size:14px; line-height:22px; color:#555555; margin-top:25px;">
    Regards,<br>
    <strong>Workassist Team</strong>
</p>