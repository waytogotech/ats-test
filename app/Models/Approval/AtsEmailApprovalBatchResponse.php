<?php

namespace App\Models\Approval;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class AtsEmailApprovalBatchResponse extends Model
{
    protected $table = 'ats_email_approval_batch_responses';

    protected $fillable = [
        'batch_item_id',
        'batch_recipient_id',
        'status',
        'reviewed_by',
        'reviewed_at',
        'remarks',
        'response_source',
    ];

    protected $attributes = [
        'status' => 'pending',
    ];

    protected $casts = [
        'batch_item_id' => 'integer',
        'batch_recipient_id' => 'integer',
        'reviewed_by' => 'integer',
        'reviewed_at' => 'datetime',
    ];

    public function item()
    {
        return $this->belongsTo(
            AtsEmailApprovalBatchItem::class,
            'batch_item_id'
        );
    }

    public function recipient()
    {
        return $this->belongsTo(
            AtsEmailApprovalBatchRecipient::class,
            'batch_recipient_id'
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
