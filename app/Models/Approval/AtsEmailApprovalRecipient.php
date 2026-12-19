<?php

namespace App\Models\Approval;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class AtsEmailApprovalRecipient extends Model
{
    protected $table = 'ats_email_approval_recipients';

    protected $fillable = [
        'email_approval_id',
        'recipient_type',
        'recipient_id',
        'mandatory_approval',
        'name',
        'email',
        'email_status',
        'status',
        'email_sent_at',
        'send_count',
        'reviewed_by',
        'reviewed_at',
        'remarks',
        'approval_token_hash',
        'token_expires_at',
        'token_used_at',
        'last_sent_at',
        'validity_days',
        'response_source',
    ];

    protected $attributes = [
        'mandatory_approval' => 0,
        'email_status' => 'pending',
        'status' => 'pending',
        'send_count' => 0,
        'validity_days' => 7,
    ];

    protected $hidden = [
        'approval_token_hash',
    ];

    protected $casts = [
        'email_approval_id' => 'integer',
        'recipient_id' => 'integer',
        'mandatory_approval' => 'integer',
        'send_count' => 'integer',
        'reviewed_by' => 'integer',
        'validity_days' => 'integer',
        'email_sent_at' => 'datetime',
        'reviewed_at' => 'datetime',
        'token_expires_at' => 'datetime',
        'token_used_at' => 'datetime',
        'last_sent_at' => 'datetime',
    ];

    public function emailApproval()
    {
        return $this->belongsTo(
            AtsEmailApproval::class,
            'email_approval_id'
        );
    }

    public function reviewer()
    {
        return $this->belongsTo(
            User::class,
            'reviewed_by'
        );
    }
}
