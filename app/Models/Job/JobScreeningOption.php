<?php

namespace App\Models\Job;

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Eloquent\Model;
use App\Models\Job\JobScreeningQuestion;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class JobScreeningOption extends Model
{
    use HasFactory;
    protected $table ="ats_job_screening_options";
    protected $fillable = ['job_screening_question_id', 'option'];
        protected $dates = ['created_at', 'updated_at'];


    
    public function question()
    {
        return $this->belongsTo(JobScreeningQuestion::class, 'job_screening_question_id');
    }
    public function getCreatedAtAttribute($value)
    {
        // Format created_at attribute as desired (e.g., 2 Jun 2023)
        return $this->asDateTime($value)->format('j M Y');
    }

    public function getUpdatedAtAttribute($value)
    {
        // Format updated_at attribute as desired (e.g., 2 Jun 2023)
        return $this->asDateTime($value)->format('j M Y');
    }

}
