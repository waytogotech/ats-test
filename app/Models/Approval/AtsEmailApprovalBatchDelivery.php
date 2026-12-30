<?php

namespace App\Models\Approval;

use Illuminate\Database\Eloquent\Model;

class AtsEmailApprovalBatchDelivery extends Model
{
    protected $table =
        'ats_email_approval_batch_deliveries';

    protected $fillable = [
        'batch_id',
        'batch_recipient_id',
        'delivery_type',
        'batch_item_ids',
        'approval_token_hash',
        'token_expires_at',
        'email_status',
        'failure_reason',
        'email_sent_at',
        'created_by',
    ];

    protected $casts = [
        'batch_id' => 'integer',
        'batch_recipient_id' => 'integer',
        'batch_item_ids' => 'array',
        'token_expires_at' => 'datetime',
        'email_sent_at' => 'datetime',
        'created_by' => 'integer',
    ];

    protected $hidden = [
        'approval_token_hash',
    ];

    public function batch()
    {
        return $this->belongsTo(
            AtsEmailApprovalBatch::class,
            'batch_id'
        );
    }

    public function recipient()
    {
        return $this->belongsTo(
            AtsEmailApprovalBatchRecipient::class,
            'batch_recipient_id'
        );
    }
}
