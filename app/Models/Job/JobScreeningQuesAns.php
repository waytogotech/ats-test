<?php

namespace App\Models\Job;

use App\Models\Job\JobScreeningQuestion;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class JobScreeningQuesAns extends Model
{
    use HasFactory;
    protected $table="ats_job_screening_ques_ans";
    protected $fillable =['job_seeker_id','job_id','application_id','question_id','answer'];

    public function questions()
    {
        return $this->belongsTo(JobScreeningQuestion::class, 'question_id','id');
    }
}
