<?php

namespace App\Models\Job;

use App\Models\Company\AtsCompany;
use App\Models\Company\AtsCompanyHrContact;
use Illuminate\Database\Eloquent\Model;

class AtsJobCompanyDetail extends Model
{
    protected $table =
        'ats_job_company_details';

    protected $fillable = [
        'job_basic_detail_id',
        'company_id',
        'primary_hr_contact_id',
        'external_hr_contact_id',
        'visibility_type',
    ];

    protected $casts = [
        'job_basic_detail_id' =>
            'integer',

        'company_id' =>
            'integer',

        'primary_hr_contact_id' =>
            'integer',

        'external_hr_contact_id' =>
            'integer',
    ];

    public function job()
    {
        return $this->belongsTo(
            JobBasicDetail::class,
            'job_basic_detail_id'
        );
    }

    public function company()
    {
        return $this->belongsTo(
            AtsCompany::class,
            'company_id'
        );
    }

    public function primaryHr()
    {
        return $this->belongsTo(
            AtsCompanyHrContact::class,
            'primary_hr_contact_id'
        );
    }

    public function externalHr()
    {
        return $this->belongsTo(
            AtsCompanyHrContact::class,
            'external_hr_contact_id'
        );
    }
}
