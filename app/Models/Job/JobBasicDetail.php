<?php

namespace App\Models\Job;

use App\Models\AtsCommon\AtsJobMapping;
use App\Models\Common\City;
use App\Models\User;
use App\Models\Common\CoreCompetency;
use App\Models\Common\Entity;
use App\Models\Common\FunctionalArea;
use App\Models\Common\Language;
use App\Models\Common\LeadershipCompetency;
use App\Models\Common\RangeEntity;
use App\Models\Common\Status;
use App\Models\Common\WorkLevelCompetency;
use App\Models\Job\JobApplication;
use App\Models\Job\AtsJobApplication;
use App\Models\Job\JobCoreCompetency;
use App\Models\Job\JobLeadershipCompetency;
use App\Models\Job\JobPrimaryResponsibilityDetail;
use App\Models\Job\JobRoleSpecific;
use App\Models\Job\JobWorkLevel;
use App\Models\Pipeline\Pipeline;
use App\Models\Quiz\QuizJobTagged;
use App\Models\Recruiter\JobHistory;
use App\Models\Recruiter\Recruiter;
use App\Models\Recruiter\RecruiterCompanyDetail;
use App\Models\Recruiter\RecruiterProfessionalDetail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use App\Models\Candidates\CandidatePipelineMapping;
use App\Models\Job\AtsJobCompanyDetail;
use App\Models\Job\AtsJobInternalRecruiterResponsibility;
use App\Models\Company\AtsCompany;


class JobBasicDetail extends Model
{
    use HasFactory;
    protected $table = "ats_job_basic_details";
        protected $dates = ['created_at', 'updated_at'];
         protected $appends = ['published_language_name'];

    protected $fillable = [
        'recruiter_id',
        'job_title',
        'publish_language',
        'slug',
        'industry_id',
        'specialization_id',
        'functional_area_id',
        'min_experience_id',
        'max_experience_id',
        'ctc_type',
        'fixed_ctc',
        'min_ctc',
        'max_ctc',
        'educational_qualification_id',
        'num_open_position',
        'job_post_stage',
        'industry_other',
        'qualification_other',
        'functional_area_other',
        'skills_other',
        'status_id',
        'admin_status_id',
        'is_published',
        'status_changed_by_id',
        'approved_date',
        'rejected_date',
        'read_at_by_admin',
        'view_count',
        'job_post_date',
    ];
    
   protected static function booted()
{
    static::created(function ($model) {
        // Invalidate caches for published_job_languages if status_id is 26 or 29
        if (in_array($model->status_id, [26, 29])) {
            Cache::forget('published_job_languages');
            Cache::forget('all_jobs_total');
            Cache::forget('popular_jobs_total');
            Cache::forget('jobs_by_category');
            Cache::forget('single_job_category_' . $model->industry_id);
        }
        // Invalidate job_preview and similar_jobs caches
        Cache::forget('job_preview_' . $model->slug);
        Cache::forget('similar_jobs_slug_' . $model->slug);
        Cache::forget('similar_jobs_' . md5(json_encode([$model->slug])));
        // Invalidate search and suggestion caches (generic, as specific query keys are unknown)
        Cache::forget('job_search_' . md5(json_encode([])));
        Cache::forget('job_suggestion_search_' . md5(''));
        Cache::forget('category_suggestion_search_' . md5(''));
        // Invalidate related caches (e.g., work level, competencies)
        Cache::forget('job_work_level_' . $model->id);
        Cache::forget('job_core_competency_' . $model->id);
        Cache::forget('job_leadership_' . $model->id);
        Cache::forget('job_role_specific_' . $model->id);
        // Invalidate all_jobs and popular_jobs pages (first page as fallback)
        Cache::forget('all_jobs_page_1');
        Cache::forget('popular_jobs_page_1');
    });

    static::updating(function ($model) {
        // Invalidate caches if relevant fields change
        if ($model->isDirty('status_id') || $model->isDirty('publish_language') || $model->isDirty('slug') || $model->isDirty('view_count') || $model->isDirty('is_published') || $model->isDirty('industry_id') || $model->isDirty('job_post_date')) {
            if ($model->isDirty('status_id') || $model->isDirty('publish_language') || $model->isDirty('is_published') || $model->isDirty('industry_id') || $model->isDirty('job_post_date')) {
                Cache::forget('published_job_languages');
                Cache::forget('all_jobs_total');
                Cache::forget('popular_jobs_total');
                Cache::forget('jobs_by_category');
                Cache::forget('single_job_category_' . $model->industry_id);
                Cache::forget('single_job_category_' . $model->getOriginal('industry_id'));
            }
            // Invalidate job_preview and similar_jobs caches for old and new slug
            Cache::forget('job_preview_' . $model->getOriginal('slug'));
            Cache::forget('job_preview_' . $model->slug);
            Cache::forget('similar_jobs_slug_' . $model->getOriginal('slug'));
            Cache::forget('similar_jobs_slug_' . $model->slug);
            Cache::forget('similar_jobs_' . md5(json_encode([$model->getOriginal('slug')])));
            Cache::forget('similar_jobs_' . md5(json_encode([$model->slug])));
            // Invalidate search and suggestion caches
            Cache::forget('job_search_' . md5(json_encode([])));
            Cache::forget('job_suggestion_search_' . md5(''));
            Cache::forget('category_suggestion_search_' . md5(''));
            // Invalidate related caches
            Cache::forget('job_work_level_' . $model->id);
            Cache::forget('job_core_competency_' . $model->id);
            Cache::forget('job_leadership_' . $model->id);
            Cache::forget('job_role_specific_' . $model->id);
            // Invalidate all_jobs and popular_jobs pages
            Cache::forget('all_jobs_page_1');
            Cache::forget('popular_jobs_page_1');
        }
    });

    static::deleted(function ($model) {
        // Invalidate caches for published_job_languages if status_id is 26 or 29
        if (in_array($model->status_id, [26, 29])) {
            Cache::forget('published_job_languages');
            Cache::forget('all_jobs_total');
            Cache::forget('popular_jobs_total');
            Cache::forget('jobs_by_category');
            Cache::forget('single_job_category_' . $model->industry_id);
        }
        // Invalidate job_preview and similar_jobs caches
        Cache::forget('job_preview_' . $model->slug);
        Cache::forget('similar_jobs_slug_' . $model->slug);
        Cache::forget('similar_jobs_' . md5(json_encode([$model->slug])));
        // Invalidate search and suggestion caches
        Cache::forget('job_search_' . md5(json_encode([])));
        Cache::forget('job_suggestion_search_' . md5(''));
        Cache::forget('category_suggestion_search_' . md5(''));
        // Invalidate related caches
        Cache::forget('job_work_level_' . $model->id);
        Cache::forget('job_core_competency_' . $model->id);
        Cache::forget('job_leadership_' . $model->id);
        Cache::forget('job_role_specific_' . $model->id);
        // Invalidate all_jobs and popular_jobs pages
        Cache::forget('all_jobs_page_1');
        Cache::forget('popular_jobs_page_1');
    });
}
    
    public function language()
    {
        return $this->belongsTo(Language::class, 'publish_language', 'code');
    }
    public function atsRecruiter()
{
    return $this->belongsTo(User::class, 'recruiter_id');
}
  
    public function getPublishedLanguageNameAttribute()
    {
        return $this->language ? $this->language->name : null;
    }
    public function atsNewJobApplications()
{
    return $this->atsJobApplications()
        ->whereDate('applied_at', now()->toDateString());
}
public function atsPostedJobApplications()
{
    return $this->hasMany(
        AtsJobApplication::class,
        'job_id',
        'id'
    )->where('job_source', 'ats_posted_workassist_job');
}

public function atsPostedNewJobApplications()
{
    return $this->atsPostedJobApplications()
        ->whereDate('applied_at', now()->toDateString());
}

    public function recruiterCompanyDetail()
    {
        return $this->belongsTo(RecruiterCompanyDetail::class, 'recruiter_id','recruiter_id');
    }
    public function atsJobApplications()
{
    return $this->hasMany(
        AtsJobApplication::class,
        'job_id',
        'id'
    )->where('job_source', 'ats_jobs_only');
}
 
     public function quizJobTagged()
    {
        return $this->hasMany(QuizJobTagged::class, 'job_id');
    }

    public function candidatePipelineMappings()
{
    return $this->hasMany(CandidatePipelineMapping::class, 'job_id');
}

 public function approvalQueries()
{
    return $this->hasMany(
        \App\Models\AtsCommon\AtsApprovalQuery::class,
        'job_id',
        'id'
    )->where('approval_type', 'job');
}


    public function industry()
    {
        return $this->belongsTo(Entity::class, 'industry_id');
    }
    public function specialization()
    {
        return $this->belongsTo(Entity::class, 'specialization_id');
    }
    public function functionalArea()
    {
        return $this->belongsTo(FunctionalArea::class, 'functional_area_id');
    }
    public function minExperience()
    {
        return $this->belongsTo(RangeEntity::class, 'min_experience_id');
    }

    public function jobHistory()
    {
        return $this->hasOne(JobHistory::class, 'job_id');
    }
    public function maxExperience()
    {
        return $this->belongsTo(RangeEntity::class, 'max_experience_id');
    }

    public function educationalQualification()
    {
        return $this->belongsTo(Entity::class, 'educational_qualification_id');
    }

    public function jobLocation()
    {
        return $this->belongsToMany(City::class, 'ats_job_locations', 'job_basic_detail_id', 'job_location_id');
    }
    public function preferredSkill()
    {
        return $this->belongsToMany(Entity::class, 'ats_job_preferred_skills', 'job_basic_detail_id', 'preferred_skill_id');
    }
  public function primaryResponsibilityDetail()
{
    return $this->hasOne(JobPrimaryResponsibilityDetail::class, 'job_basic_detail_id');
}
    public function status()
    {
        return $this->belongsTo(Status::class, 'status_id');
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


    public function jobApplications()
    {
        return $this->hasMany(JobApplication::class, 'job_id');
    }

    public function mappings()
{
    return $this->hasMany(AtsJobMapping::class, 'ats_job_id');
}

public function workassistMapping()
{
    return $this->hasOne(AtsJobMapping::class, 'ats_job_id')
        ->where('external_platform', 'workassist');
}


    // Competency
public function workLevel()
{
    return $this->hasOne(JobWorkLevel::class, 'job_basic_detail_id');
}

public function coreCompetency()
{
    return $this->belongsToMany(
        CoreCompetency::class,
        'ats_job_core_competencies',
        'job_basic_detail_id',
        'core_competency_id'
    );
}

public function leadershipCompetency()
{
    return $this->belongsToMany(
        LeadershipCompetency::class,
        'ats_job_leadership_competencies',
        'job_basic_detail_id',
        'leadership_competency_id'
    );
}

public function roleSpecific()
{
    return $this->hasMany(JobRoleSpecific::class, 'job_basic_detail_id');
}

public function companyDetail()
{
    return $this->hasOne(
        AtsJobCompanyDetail::class,
        'job_basic_detail_id'
    );
}

public function visibilityUsers()
{
    return $this->belongsToMany(
        User::class,
        'ats_job_visibility_users',
        'job_basic_detail_id',
        'user_id'
    )->withTimestamps();
}

public function internalRecruiterResponsibilities()
{
    return $this->hasMany(
        AtsJobInternalRecruiterResponsibility::class,
        'job_basic_detail_id'
    );
}
public function company()
{
    return $this->belongsTo(
        AtsCompany::class,
        'company_id',
        'id'
    );
}
}