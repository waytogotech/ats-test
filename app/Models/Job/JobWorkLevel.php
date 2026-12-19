<?php

namespace App\Models\Job;

use App\Models\Common\WorkLevelCompetency;
use App\Models\Job\JobBasicDetail;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class JobWorkLevel extends Model
{
    use HasFactory;
    protected $table = "ats_job_work_levels";
    protected $fillable = [
        'job_basic_detail_id',
        'work_level_competency_id',
    ];

    public function job_basic_detail()
    {
        return $this->belongsTo(JobBasicDetail::class, 'job_basic_detail_id');
    }
    public function workLevelCompetency()
{
    return $this->belongsTo(
        WorkLevelCompetency::class,
        'work_level_competency_id',
        'id'
    );
}
}
