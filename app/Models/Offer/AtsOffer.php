<?php

namespace App\Models\Offer;

use App\Models\Candidates\CandidatePipelineMapping;
use Illuminate\Database\Eloquent\Model;
use App\Models\User;
use App\Models\Pipeline\PipelineStage;

class AtsOffer extends Model
{
    protected $table = 'ats_offers';

    protected $fillable = [
        'candidate_pipeline_mapping_id',
        'created_by',

        'legal_entity',
        'employment_type',
        'work_location',
        'work_model',
        'employment_start_date',
        'probation_period',
        'notice_period_days',
        'offer_expiry_date',

        'reporting_manager_name',
        'cost_center',
        'department',

        'currency',
        'annual_ctc',
        'monthly_ctc',
        'payment_frequency',

        'offer_letter_template_id',

        'send_mode',
        'email_to',
        'email_subject',
        'email_message',

        'status',
        'result',
        'pipeline_stage_id',
'sent_at',
'last_sent_at',
'send_count',
'completed_at',
'decision_by',
'decision_at',
'decision_note',
'offer_letter_content',
'email_sent_at',
    ];

    protected $casts = [
        'candidate_pipeline_mapping_id' => 'integer',
        'email_sent_at' => 'datetime',
        'created_by' => 'integer',
        'employment_start_date' => 'date:Y-m-d',
        'notice_period_days' => 'integer',
        'offer_expiry_date' => 'date:Y-m-d',
        'annual_ctc' => 'decimal:2',
        'monthly_ctc' => 'decimal:2',
        'offer_letter_template_id' => 'integer',
        'pipeline_stage_id' => 'integer',
'sent_at' => 'datetime',
'last_sent_at' => 'datetime',
'send_count' => 'integer',
'completed_at' => 'datetime',
'decision_by' => 'integer',
'decision_at' => 'datetime',
    ];

    public function pipelineMapping()
    {
        return $this->belongsTo(
            CandidatePipelineMapping::class,
            'candidate_pipeline_mapping_id'
        );
    }
    public function pipelineStage()
{
    return $this->belongsTo(
        PipelineStage::class,
        'pipeline_stage_id'
    );
}

public function decisionMaker()
{
    return $this->belongsTo(
        User::class,
        'decision_by'
    );
}

    public function compensationComponents()
    {
        return $this->hasMany(
            AtsOfferCompensationComponent::class,
            'offer_id'
        )->orderBy('id');
    }

    public function attachments()
    {
        return $this->hasMany(
            AtsOfferAttachment::class,
            'offer_id'
        )->orderBy('id');
    }

    public function offerLetterTemplate()
    {
        return $this->belongsTo(
            AtsOfferLetterTemplate::class,
            'offer_letter_template_id'
        );
    }

    public function creator()
    {
        return $this->belongsTo(
            User::class,
            'created_by'
        );
    }
}
