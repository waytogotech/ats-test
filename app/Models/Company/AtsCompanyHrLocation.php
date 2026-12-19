<?php

namespace App\Models\Company;

use Illuminate\Database\Eloquent\Model;

class AtsCompanyHrLocation extends Model
{
    protected $table = 'ats_company_hr_locations';

    protected $fillable = [
        'hr_contact_id',
        'hiring_scope',
        'city',
        'state',
        'area',
        'sort_order',
    ];

    protected $casts = [
        'hr_contact_id' => 'integer',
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