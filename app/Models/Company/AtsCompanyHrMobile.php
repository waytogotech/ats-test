<?php

namespace App\Models\Company;

use Illuminate\Database\Eloquent\Model;

class AtsCompanyHrMobile extends Model
{
    protected $table = 'ats_company_hr_mobiles';

    protected $fillable = [
        'hr_contact_id',
        'country_code',
        'mobile_number',
        'is_primary',
        'sort_order',
    ];

    protected $casts = [
        'hr_contact_id' => 'integer',
        'is_primary' => 'boolean',
        'sort_order' => 'integer',
    ];

    public function hrContact()
    {
        return $this->belongsTo(
            AtsCompanyHrContact::class,
            'hr_contact_id'
        );
    }
}
