<?php

namespace App\Models\Company;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class AtsCompanyInternalOwner extends Model
{
    protected $table = 'ats_company_internal_owners';

    protected $fillable = [
        'company_id',
        'user_id',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'user_id' => 'integer',
    ];

    public function company()
    {
        return $this->belongsTo(
            AtsCompany::class,
            'company_id'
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
