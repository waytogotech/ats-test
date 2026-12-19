<?php

namespace App\Models\Company;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class AtsCompanyHrContact extends Model
{
    protected $table = 'ats_company_hr_contacts';

    protected $fillable = [
        'company_id',
        'full_name',
        'work_email',
        'designation',
        'profile_photo_path',
        'status',
        'is_primary',
        'hiring_updates',
        'interview_coordination',
        'offer_communication',
        'comment',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'is_primary' => 'boolean',
        'hiring_updates' => 'boolean',
        'interview_coordination' => 'boolean',
        'offer_communication' => 'boolean',
        'created_by' => 'integer',
        'updated_by' => 'integer',
    ];

    public function company()
    {
        return $this->belongsTo(AtsCompany::class, 'company_id');
    }

    public function mobiles()
    {
        return $this->hasMany(AtsCompanyHrMobile::class, 'hr_contact_id')
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    public function locations()
    {
        return $this->hasMany(AtsCompanyHrLocation::class, 'hr_contact_id')
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    public function internalRecruiters()
    {
        return $this->belongsToMany(
            User::class,
            'ats_company_hr_internal_recruiters',
            'hr_contact_id',
            'user_id'
        )->withTimestamps();
    }

    public function comments()
    {
        return $this->hasMany(
            AtsCompanyHrComment::class,
            'hr_contact_id'
        )
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
