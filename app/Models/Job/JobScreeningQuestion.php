<?php

namespace App\Models\Job;

use App\Models\Job\JobDetail;
use App\Models\Job\JobScreeningOption;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class JobScreeningQuestion extends Model
{
    use HasFactory;
    protected $table ="ats_job_screening_questions";
    protected $fillable = [
        'primary_responsibility_detail_id',
        'master_question_id',
        'question',
        'is_mandate',
        'type',
    ];
    
  public function options()
{
    return $this->hasMany(JobScreeningOption::class, 'job_screening_question_id');
}
    public function primaryResponsibility()
    {
        return $this->belongsTo(JobPrimaryResponsibilityDetail::class, 'primary_responsibility_detail_id');
    }
 
}
