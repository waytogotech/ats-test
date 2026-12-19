<?php

namespace App\Models\Pipeline;

use App\Models\Job\JobBasicDetail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class JobPipelineMapping extends Model
{
    use HasFactory;

    protected $table = 'ats_job_pipeline_mappings';

    protected $fillable = [
        'organization_id',
        'created_by',
        'job_source',
        'job_id',
        'external_job_id',
        'pipeline_id',
        'status',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'created_by' => 'integer',
        'job_id' => 'integer',
        'external_job_id' => 'integer',
        'pipeline_id' => 'integer',
    ];

    public function job()
    {
        return $this->belongsTo(JobBasicDetail::class, 'job_id');
    }

    public function pipeline()
    {
        return $this->belongsTo(Pipeline::class, 'pipeline_id');
    }
}
