<?php

namespace App\Models\Interview;

use Illuminate\Database\Eloquent\Model;

class AtsInterviewFeedback extends Model
{
    protected $table = 'ats_interview_feedbacks';

    protected $fillable = [
        'interview_id',
        'interview_interviewer_id',
        'interviewer_id',
        'rating',
        'recommendation',
        'feedback',
        'submitted_at',
    ];

    protected $casts = [
        'rating' => 'integer',
        'submitted_at' => 'datetime',
    ];

    public function interview()
    {
        return $this->belongsTo(AtsInterview::class, 'interview_id');
    }

    public function interviewInterviewer()
    {
        return $this->belongsTo(AtsInterviewInterviewer::class, 'interview_interviewer_id');
    }
}
