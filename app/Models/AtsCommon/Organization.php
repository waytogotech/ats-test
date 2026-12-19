<?php

namespace App\Models\AtsCommon;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Organization extends Model
{
    use SoftDeletes;
 protected $table = 'ats_master_organizations';
    protected $fillable = [
        'name',
        'code',
        'email',
        'phone',
        'website',
        'logo',
        'type',
        'is_active'
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    /*
    |--------------------------------------------------------------------------
    | Relationships
    |--------------------------------------------------------------------------
    */

    public function users()
    {
        return $this->hasMany(
            \App\Models\User::class,
            'organization_id'
        );
    }

    public function jobs()
    {
        return $this->hasMany(
            \App\Models\Ats\Job::class,
            'organization_id'
        );
    }
}
