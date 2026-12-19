<?php

namespace App\Models\Job;

use App\Models\Common\Entity;
use App\Models\Job\JobDetail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class JobType extends Model
{
    use HasFactory;
    protected $table ="ats_job_types";
    protected $fillable = [
        'job_detail_id',
        'job_type_id',
    ];
   
    public function jobDetail()
    {
        return $this->belongsTo(JobDetail::class, 'job_detail_id');
    }
    public function jobType()
    {
        return $this->belongsTo(Entity::class, 'job_type_id');
    }
}
