<?php

namespace App\Models\Company;

use App\Models\Pipeline\Pipeline;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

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
        'status',
        'created_by',
        'updated_by',
        'tracker_fields',
        'manual_tracker_fields',
    ];

    protected $attributes = [
        'candidate_ownership_days' => 7,
    ];

    protected $casts = [
        'candidate_ownership_days' => 'integer',
        'tracker_fields' => 'array',
        'manual_tracker_fields' => 'array',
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

    public function getCompanyLogoUrlAttribute(): ?string
    {
        $path = trim(
            (string) $this->company_logo_path
        );

        if ($path === '') {
            return null;
        }

        // Already stored full URL.
        if (preg_match('#^https?://#i', $path)) {
            return $path;
        }

        // Support existing relative paths.
        $relativePath = $this->companyLogoStoragePath();

        return $relativePath
            ? asset('storage/'.$relativePath)
            : null;
    }

    public function companyLogoStoragePath(): ?string
    {
        $path = trim(
            (string) $this->company_logo_path
        );

        if ($path === '') {
            return null;
        }

        if (preg_match('#^https?://#i', $path)) {

            $urlPath = parse_url(
                $path,
                PHP_URL_PATH
            );

            if (! is_string($urlPath)) {
                return null;
            }

            $position = strrpos(
                $urlPath,
                '/storage/companies/logos/'
            );

            if ($position === false) {
                return null;
            }

            $path = substr(
                $urlPath,
                $position + strlen('/storage/')
            );
        }

        $path = ltrim($path, '/');

        if (str_starts_with($path, 'storage/')) {
            $path = substr(
                $path,
                strlen('storage/')
            );
        }

        // Restrict deletion to company logo files.
        if (! preg_match(
            '#^companies/logos/[a-zA-Z0-9][a-zA-Z0-9._-]*$#D',
            $path
        )) {
            return null;
        }

        return $path;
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
