<div style="max-width:750px;margin:0 auto;padding:25px;font-family:Arial,sans-serif;color:#333333;">

    <h2 style="margin:0 0 20px;color:#333333;">
        Employment Offer Letter
    </h2>

    <p style="font-size:15px;line-height:24px;">
        Dear {{ $candidateName }},
    </p>

    @if(!empty($offer->email_message))
        <p style="font-size:15px;line-height:24px;">
            {!! nl2br(e($offer->email_message)) !!}
        </p>
    @else
        <p style="font-size:15px;line-height:24px;">
            We are pleased to share your employment offer letter.
            Please review the offer details below.
        </p>
    @endif

    <div style="margin:25px 0;padding:20px;border:1px solid #dddddd;border-radius:6px;">

        {!! $offer->offer_letter_content !!}

    </div>

    @if($offer->attachments->isNotEmpty())
        <p style="font-size:14px;line-height:22px;">
            Please also review the documents attached to this email.
        </p>
    @endif

    <p style="font-size:14px;line-height:22px;">
        Regards,<br>
        <strong>HR Team</strong><br>
        {{ $offer->legal_entity ?: 'Workassist' }}
    </p>

</div>