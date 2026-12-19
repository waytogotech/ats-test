<?php

namespace App\Models\Company;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class AtsCompanyHrComment extends Model
{
    protected $table = 'ats_company_hr_comments';

    protected $fillable = [
        'hr_contact_id',
        'commented_by',
        'comment',
    ];

    protected $casts = [
        'hr_contact_id' => 'integer',
        'commented_by' => 'integer',
    ];

    public function hrContact()
    {
        return $this->belongsTo(
            AtsCompanyHrContact::class,
            'hr_contact_id'
        );
    }

    public function commenter()
    {
        return $this->belongsTo(
            User::class,
            'commented_by'
        );
    }
}
