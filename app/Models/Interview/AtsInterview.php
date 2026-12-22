<?php

namespace App\Models\Interview;

use App\Models\Candidates\Candidate;
use App\Models\Candidates\CandidatePipelineMapping;
use App\Models\Job\JobBasicDetail;
use App\Models\Pipeline\Pipeline;
use App\Models\Pipeline\PipelineStage;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Route;

class AtsInterview extends Model
{
    use SoftDeletes;

    protected $table = 'ats_interviews';

    protected $fillable = [
        'candidate_id',
        'candidate_source',
        'external_candidate_id',

        'job_id',
        'job_source',
        'external_job_id',

        'candidate_pipeline_mapping_id',
        'pipeline_id',
        'pipeline_stage_id',

        'interview_title',
        'description',
        'interview_type',

        'interview_date',
        'start_time',
        'end_time',
        'duration_minutes',
        'time_zone',

        'interviewer_added',

        'meeting_link_added',
        'meeting_link_type',
        'meeting_link',

        'google_calendar_event_id',
        'google_meet_conference_id',
        'google_calendar_event_link',

        'location_added',
        'location',

        'candidate_calendar_invite',
        'interviewer_calendar_invite',
        'candidate_note',

        'preparation_instructions',
        'preparation_attachment',

        'status',
        'result',

        'decision_by',
        'decision_at',
        'decision_note',

        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'interview_date' => 'date:Y-m-d',
        'duration_minutes' => 'integer',

        'interviewer_added' => 'boolean',
        'meeting_link_added' => 'boolean',
        'location_added' => 'boolean',

        'candidate_calendar_invite' => 'boolean',
        'interviewer_calendar_invite' => 'boolean',

        'decision_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'deleted_at' => 'datetime',
    ];

    protected $appends = [
        'interviewer_display',
        'meeting_link_display',
        'location_display',
        'preparation_attachment_name',
        'preparation_attachment_url',
    ];

    public function interviewers()
    {
        return $this->hasMany(
            AtsInterviewInterviewer::class,
            'interview_id'
        );
    }

    public function feedbacks()
    {
        return $this->hasMany(
            AtsInterviewFeedback::class,
            'interview_id'
        );
    }

    public function candidate()
    {
        return $this->belongsTo(
            Candidate::class,
            'candidate_id'
        );
    }

    public function job()
    {
        return $this->belongsTo(
            JobBasicDetail::class,
            'job_id'
        );
    }

    public function pipelineMapping()
    {
        return $this->belongsTo(
            CandidatePipelineMapping::class,
            'candidate_pipeline_mapping_id'
        );
    }

    public function pipeline()
    {
        return $this->belongsTo(
            Pipeline::class,
            'pipeline_id'
        );
    }

    public function pipelineStage()
    {
        return $this->belongsTo(
            PipelineStage::class,
            'pipeline_stage_id'
        );
    }

    public function creator()
    {
        return $this->belongsTo(
            User::class,
            'created_by'
        );
    }

    public function updater()
    {
        return $this->belongsTo(
            User::class,
            'updated_by'
        );
    }

    public function decisionMaker()
    {
        return $this->belongsTo(
            User::class,
            'decision_by'
        );
    }

    public function getInterviewerDisplayAttribute(): string
    {
        return $this->interviewer_added
            ? 'Interviewers added'
            : 'Will update soon';
    }

    public function getMeetingLinkDisplayAttribute(): ?string
    {
        if ($this->interview_type !== 'video_call') {
            return null;
        }

        if (! $this->meeting_link_added) {
            return 'Will update soon';
        }

        if (! empty($this->meeting_link)) {
            return $this->meeting_link;
        }

        return $this->meeting_link_type === 'auto_generate'
            ? 'Meeting link will be generated'
            : 'Will update soon';
    }

    public function getLocationDisplayAttribute(): ?string
    {
        if ($this->interview_type !== 'on_site') {
            return null;
        }

        return $this->location_added && ! empty($this->location)
            ? $this->location
            : 'Will update soon';
    }

    public function getPreparationAttachmentNameAttribute(): ?string
    {
        return $this->preparation_attachment
            ? basename($this->preparation_attachment)
            : null;
    }

    public function getPreparationAttachmentUrlAttribute(): ?string
    {
        return $this->preparation_attachment && Route::has('ats.interviews.preparation-attachment')
            ? route('ats.interviews.preparation-attachment', ['id' => $this->id])
            : null;
    }
}
