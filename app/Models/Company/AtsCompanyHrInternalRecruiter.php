<?php

namespace App\Models\Company;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class AtsCompanyHrInternalRecruiter extends Model
{
    protected $table =
        'ats_company_hr_internal_recruiters';

    protected $fillable = [
        'hr_contact_id',
        'user_id',
    ];

    protected $casts = [
        'hr_contact_id' => 'integer',
        'user_id' => 'integer',
    ];

    public function hrContact()
    {
        return $this->belongsTo(
            AtsCompanyHrContact::class,
            'hr_contact_id'
        );
    }

    public function user()
    {
        return $this->belongsTo(
            User::class,
            'user_id'
        );
    }
}
