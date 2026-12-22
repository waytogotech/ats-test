<?php

namespace App\Models\Candidates;

use App\Models\Candidates\CandidatePipelineMapping;
use App\Models\Candidates\CandidateProfessionalDetail;
use App\Models\Candidates\CandidateResume;
use App\Models\Candidates\CandidateSkill;
use App\Models\Candidates\CandidateTag;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Candidate extends Model
{
    use HasFactory;

    protected $table = 'ats_candidates';

    protected $fillable = [
        'organization_id',
        'created_by',
        'full_name',
        'email',
        'mobile_country_code',
        'mobile_number',
        'current_location',
        'notice_period',
        'gender',
        'date_of_birth',
        'linkedin_profile',
        'current_ctc',
        'current_ctc_currency',
        'current_ctc_unit',
        'source',
        'current_job_status',
        'relocation_preference',
        'notes',
        'status',
    ];

    protected $casts = [
        'date_of_birth' => 'date',
    ];

    public function professionalDetail()
    {
        return $this->hasOne(CandidateProfessionalDetail::class, 'candidate_id');
    }

    public function previousExperiences()
{
    return $this->hasMany(
        CandidatePreviousExperience::class,
        'candidate_id'
    );
}
    public function skills()
    {
        return $this->hasMany(CandidateSkill::class, 'candidate_id');
    }

    public function tags()
    {
        return $this->hasMany(CandidateTag::class, 'candidate_id');
    }

    public function resumes()
    {
        return $this->hasMany(CandidateResume::class, 'candidate_id');
    }

    public function pipelineMappings()
    {
        return $this->hasMany(CandidatePipelineMapping::class, 'candidate_id');
    }

    public function latestPipelineMapping()
    {
        return $this->hasOne(CandidatePipelineMapping::class, 'candidate_id')->latestOfMany();
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
