<?php

namespace App\Models\Job;

use App\Models\Common\Entity;
use App\Models\Job\JobDetail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class JobWorkPlacetype extends Model
{
    use HasFactory;
    protected $table ="ats_job_work_placetypes";
   protected $fillable = [
    'job_primary_responsibility_detail_id',
    'work_place_id',
];
   public function primaryResponsibilityDetail()
{
    return $this->belongsTo(JobPrimaryResponsibilityDetail::class, 'job_primary_responsibility_detail_id');
}
    public function workPlace()
    {
        return $this->belongsTo(Entity::class, 'work_place_id');
    }
}
