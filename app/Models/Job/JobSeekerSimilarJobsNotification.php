<?php

namespace App\Models\Job;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class JobSeekerSimilarJobsNotification extends Model
{
    use HasFactory;
    protected $table ="ats_job_seeker_similar_jobs";
    protected $fillable = [
         'job_seeker_id',
        'skills',
        'locations',
        'industry'
    ];
}
