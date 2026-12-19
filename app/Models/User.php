<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Models\AtsCommon\AtsUserRecruiterMapping;
use App\Models\AtsCommon\Organization;
use App\Models\Department;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable, HasRoles;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
     
    protected $fillable = [
        'organization_id',
          'created_by',
        'first_name',
        'last_name',
        'email',
        'mobile_country_code',
        'mobile_number',
        'avatar',
        'email_verified_at',
        'mobile_verified_at',
        'password',
        'status',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];
    protected $appends = [
        'full_name',
        'avatar_url',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
    ];

    public function getFullNameAttribute(): string
    {
        return trim($this->first_name . ' ' . $this->last_name);
    }

    public function getAvatarUrlAttribute(): ?string
    {
        return $this->avatar
            ? asset('storage/' . $this->avatar)
            : null;
    }
    
    

   public function departments()
{
    return $this->belongsToMany(Department::class, 'department_user');
}
public function organization()
{
    return $this->belongsTo(Organization::class, 'organization_id');
}
public function recruiterMappings()
{
    return $this->hasMany(AtsUserRecruiterMapping::class, 'ats_user_id');
}

public function workassistRecruiterMapping()
{
    return $this->hasOne(AtsUserRecruiterMapping::class, 'ats_user_id')
        ->where('external_platform', 'workassist');
}
public function creator()
{
    return $this->belongsTo(User::class, 'created_by');
}

public function children()
{
    return $this->hasMany(User::class, 'created_by');
}
public function visibleUserIds()
{
    if ($this->hasRole('super-admin')) {
        return User::where('organization_id', $this->organization_id)
            ->pluck('id')
            ->toArray();
    }

    return User::where('id', $this->id)
        ->orWhere('created_by', $this->id)
        ->pluck('id')
        ->toArray();
}
}
