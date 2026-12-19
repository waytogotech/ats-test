<?php

namespace App\Models\Job;

use App\Models\Job\JobBasicDetail;
use Illuminate\Database\Eloquent\Model;
use App\Models\Common\LeadershipCompetency;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class JobLeadershipCompetency extends Model
{
    use HasFactory;
    protected $table = "ats_job_leadership_competencies";
    protected $fillable = [
        'job_basic_detail_id',
        'leadership_competency_id',
    ];
    public function job_basic_detail()
    {
        return $this->belongsTo(JobBasicDetail::class, 'job_basic_detail_id');
    }
    public function leadership()
    {
        return $this->belongsTo(LeadershipCompetency::class, 'leadership_competency_id');
    }
}
