<?php

namespace App\Models\Job;

use App\Models\Job\JobBasicDetail;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class JobRoleSpecific extends Model
{
    use HasFactory;
    protected $table = "ats_job_role_specifics";
    protected $fillable = [
        'job_basic_detail_id',
        'role_specific',
    ];


    public function job_basic_detail()
    {
        return $this->belongsTo(JobBasicDetail::class, 'job_basic_detail_id');
    }
}
