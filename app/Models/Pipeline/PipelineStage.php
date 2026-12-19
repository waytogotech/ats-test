<?php

namespace App\Models\Pipeline;

use App\Models\Candidates\CandidatePipelineMapping;
use App\Models\Interview\AtsInterview;
use App\Models\Offer\AtsOffer;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PipelineStage extends Model
{
    use HasFactory;

    protected $table = 'ats_pipeline_stages';

    protected $fillable = [
        'pipeline_id',
        'name',
        'slug',
        'sort_order',
        'is_required',
        'requires_email_approval',

        'requires_interview_schedule',
        'requires_interview_completion',

        'is_rejection_stage',
        'is_hired_stage',
        'is_offer_stage',
        'requires_offer_completion',

        'status',
    ];

    protected $casts = [
        'pipeline_id' => 'integer',
        'sort_order' => 'integer',

        'is_required' => 'boolean',
        'requires_email_approval' => 'boolean',

        'requires_interview_schedule' => 'boolean',
        'requires_interview_completion' => 'boolean',

        'is_rejection_stage' => 'boolean',
        'is_hired_stage' => 'boolean',
        'is_offer_stage' => 'boolean',
        'requires_offer_completion' => 'boolean',
    ];

    public function pipeline()
    {
        return $this->belongsTo(
            Pipeline::class,
            'pipeline_id'
        );
    }

    public function candidateMappings()
    {
        return $this->hasMany(
            CandidatePipelineMapping::class,
            'pipeline_stage_id'
        );
    }

    public function interviews()
    {
        return $this->hasMany(
            AtsInterview::class,
            'pipeline_stage_id'
        );
    }

    public function offers()
    {
        return $this->hasMany(
            AtsOffer::class,
            'pipeline_stage_id'
        );
    }
}
