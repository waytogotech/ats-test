<?php

namespace App\Models\Job;

use App\Models\Common\Entity;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class JobPreferredGender extends Model
{
    use HasFactory;
    protected $table ="ats_job_preferred_genders";
  protected $fillable = [
    'job_primary_responsibility_detail_id',
    'preferred_gender_id',
];
   
   public function primaryResponsibilityDetail()
{
    return $this->belongsTo(JobPrimaryResponsibilityDetail::class, 'job_primary_responsibility_detail_id');
}
    public function preferredGender()
    {
        return $this->belongsTo(Entity::class, 'preferred_gender_id');
    }
}
