<?php

namespace App\Models\Job;

use App\Models\Common\Entity;
use App\Models\Job\JobDetail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class JobPreferredSkill extends Model
{
    use HasFactory;
    protected $table ="ats_job_preferred_skills";
   protected $fillable = [
    'job_basic_detail_id',
    'preferred_skill_id',
];
    
   public function jobBasicDetail()
{
    return $this->belongsTo(JobBasicDetail::class, 'job_basic_detail_id');
}
    public function preferredSkill()
    {
        return $this->belongsTo(Entity::class, 'preferred_skill_id');
    }
}
