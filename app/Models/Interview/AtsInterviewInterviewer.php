<?php

namespace App\Models\Interview;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class AtsInterviewInterviewer extends Model
{
    protected $table = 'ats_interview_interviewers';

    protected $fillable = [
        'interview_id',
        'interviewer_id',
        'interviewer_type',
        'interviewer_name',
        'interviewer_email',
        'phone_country_code',
        'phone_number',
        'company',
        'designation',
        'role_in_interview',
        'calendar_invite',
        'meeting_link_access',
        'resume_access',
        'candidate_contact_access',
        'feedback_access',
        'status',
    ];

    protected $casts = [
        'calendar_invite' => 'boolean',
        'meeting_link_access' => 'boolean',
        'resume_access' => 'boolean',
        'candidate_contact_access' => 'boolean',
        'feedback_access' => 'boolean',
    ];

    public function interview()
    {
        return $this->belongsTo(AtsInterview::class, 'interview_id');
    }

    public function interviewer()
    {
        return $this->belongsTo(User::class, 'interviewer_id');
    }

    public function feedback()
    {
        return $this->hasOne(AtsInterviewFeedback::class, 'interview_interviewer_id');
    }
}
