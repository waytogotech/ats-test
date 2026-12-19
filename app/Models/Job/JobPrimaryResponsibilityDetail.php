<?php

namespace App\Models\Job;

use App\Models\Common\Entity;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Eloquent\Model;
use App\Models\Job\JobScreeningQuestion;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class JobPrimaryResponsibilityDetail extends Model
{
    use HasFactory;
    protected $table = "ats_job_primary_responsibility_details";
    protected $dates = ['created_at', 'updated_at'];

    protected $fillable = [
        'job_basic_detail_id',
        'does_reveal_company_name',
        'display_company_name',
        'primary_responsibilty',
        'job_description',
        'internship_type',
        'internship_duration',
    ];

    public function jobBasicDetail()
    {
        return $this->belongsTo(JobBasicDetail::class);
    }
   public function screeningQuestions()
{
    return $this->hasMany(JobScreeningQuestion::class, 'primary_responsibility_detail_id');
}

  public function jobType()
{
    return $this->belongsToMany(Entity::class, 'ats_job_types', 'job_primary_responsibility_detail_id', 'job_type_id');
}

public function preferredShift()
{
    return $this->belongsToMany(Entity::class, 'ats_job_preferred_shifts', 'job_primary_responsibility_detail_id', 'preferred_shift_id');
}

public function WorkPlaceType()
{
    return $this->belongsToMany(Entity::class, 'ats_job_work_placetypes', 'job_primary_responsibility_detail_id', 'work_place_id');
}

public function preferredGender()
{
    return $this->belongsToMany(Entity::class, 'ats_job_preferred_genders', 'job_primary_responsibility_detail_id', 'preferred_gender_id');
}
    public function getCreatedAtAttribute($value)
    {
        return $this->asDateTime($value)->format('j M Y');
    }

    public function getUpdatedAtAttribute($value)
    {
        return $this->asDateTime($value)->format('j M Y');
    }
}
