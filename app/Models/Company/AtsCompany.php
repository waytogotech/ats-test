<?php

namespace App\Models\Company;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use App\Models\Pipeline\Pipeline;

class AtsCompany extends Model
{
    protected $table = 'ats_companies';

    protected $fillable = [
        'company_code',
        'company_name',
        'legal_name',
        'industry',
        'website',
        'address',
        'company_logo_path',
        'candidate_ownership_days',
        'task_edit_days',
        'status',
        'created_by',
        'updated_by',
    ];

    protected $attributes = [
        'candidate_ownership_days' => 7,
        'task_edit_days' => 7,
    ];

    protected $casts = [
        'candidate_ownership_days' => 'integer',
        'task_edit_days' => 'integer',
    ];

    public function hrContacts()
    {
        return $this->hasMany(
            AtsCompanyHrContact::class,
            'company_id'
        )
            ->orderByDesc('is_primary')
            ->orderBy('id');
    }

    public function primaryHr()
    {
        return $this->hasOne(
            AtsCompanyHrContact::class,
            'company_id'
        )->where('is_primary', true);
    }

    public function internalOwners()
    {
        return $this->belongsToMany(
            User::class,
            'ats_company_internal_owners',
            'company_id',
            'user_id'
        )->withTimestamps();
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
     public function pipelines()
{
    return $this->hasMany(
        Pipeline::class,
        'company_id',
        'id'
    );
}

    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}