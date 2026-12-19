<?php

namespace App\Models\AtsCommon;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class AtsUserRecruiterMapping extends Model
{
    protected $table = 'ats_user_recruiter_mappings';
    protected $fillable = [
        'organization_id',
        'ats_user_id',
        'external_recruiter_id',
        'external_platform',
        'external_email',
        'external_mobile',
        'external_auth_key',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function organization()
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    public function atsUser()
    {
        return $this->belongsTo(User::class, 'ats_user_id');
    }
}
