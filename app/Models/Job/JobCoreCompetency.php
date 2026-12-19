<?php

namespace App\Models\Job;

use App\Models\Job\JobBasicDetail;
use App\Models\Common\CoreCompetency;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class JobCoreCompetency extends Model
{
    use HasFactory;
    protected $table = "ats_job_core_competencies";
    protected $fillable = [
        'job_basic_detail_id',
        'core_competency_id',
    ];

    public function job_basic_detail()
    {
        return $this->belongsTo(JobBasicDetail::class, 'job_basic_detail_id');
    }
    public function core_competency()
    {
        return $this->belongsTo(CoreCompetency::class, 'core_competency_id');
    }
}
