<?php

namespace App\Models\Pipeline;

use App\Models\Candidates\CandidatePipelineMapping;
use App\Models\Interview\AtsInterview;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Offer\AtsOffer;
use App\Models\Company\AtsCompany;

class Pipeline extends Model
{
    use HasFactory;

    protected $table = 'ats_pipelines';

    protected $fillable = [
        'organization_id',
        'company_id',
        'created_by',
        'name',
        'description',
        'is_default',
        'status',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'company_id' => 'integer',
        'created_by' => 'integer',
        'is_default' => 'boolean',
    ];

    public function stages()
    {
        return $this->hasMany(PipelineStage::class, 'pipeline_id')->orderBy('sort_order');
    }

    public function activeStages()
    {
        return $this->hasMany(PipelineStage::class, 'pipeline_id')
            ->where('status', 'active')
            ->orderBy('sort_order');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
    public function company()
{
    return $this->belongsTo(
        AtsCompany::class,
        'company_id',
        'id'
    );
}

    public function jobPipelineMappings()
    {
        return $this->hasMany(JobPipelineMapping::class, 'pipeline_id');
    }

    public function candidateMappings()
    {
        return $this->hasMany(CandidatePipelineMapping::class, 'pipeline_id');
    }

    public function interviews()
    {
        return $this->hasMany(AtsInterview::class, 'pipeline_id');
    }
    public function offers()
{
    return $this->hasMany(
        AtsOffer::class,
        'pipeline_id'
    );
}
}
