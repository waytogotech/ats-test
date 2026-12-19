<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AtsMisReportRecipient extends Model
{
    protected $table =
        'ats_mis_report_recipients';

    protected $fillable = [
        'organization_id',
        'name',
        'email',
        'is_active',
    ];

    protected $casts = [
        'organization_id' =>
            'integer',

        'is_active' =>
            'boolean',
    ];
}