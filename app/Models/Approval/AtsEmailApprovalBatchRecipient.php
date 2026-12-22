<?php

namespace App\Models\Approval;

use Illuminate\Database\Eloquent\Model;

class AtsEmailApprovalBatchRecipient extends Model
{
    protected $table = 'ats_email_approval_batch_recipients';

    protected $fillable = [
        'batch_id',
        'recipient_type',
        'recipient_id',
        'name',
        'email',
        'email_status',
        'send_count',
        'approval_token_hash',
        'token_expires_at',
        'email_sent_at',
        'last_sent_at',
        'last_responded_at',
        'failure_reason',
    ];

    protected $attributes = [
        'email_status' => 'pending',
        'send_count' => 0,
    ];

    protected $hidden = [
        'approval_token_hash',
    ];

    protected $casts = [
        'batch_id' => 'integer',
        'recipient_id' => 'integer',
        'send_count' => 'integer',
        'token_expires_at' => 'datetime',
        'email_sent_at' => 'datetime',
        'last_sent_at' => 'datetime',
        'last_responded_at' => 'datetime',
    ];

    public function batch()
    {
        return $this->belongsTo(
            AtsEmailApprovalBatch::class,
            'batch_id'
        );
    }

    public function responses()
    {
        return $this->hasMany(
            AtsEmailApprovalBatchResponse::class,
            'batch_recipient_id'
        );
    }
}
