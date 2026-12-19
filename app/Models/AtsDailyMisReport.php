<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AtsDailyMisReport extends Model
{
    protected $table =
        'ats_daily_mis_reports';

    protected $fillable = [
        'organization_id',
        'report_date',
        'from_datetime',
        'to_datetime',
        'metrics',
        'recipients',
        'status',
        'generated_at',
        'sent_at',
        'error_message',
    ];

    protected $casts = [
        'organization_id' =>
            'integer',

        'report_date' =>
            'date:Y-m-d',

        'from_datetime' =>
            'datetime',

        'to_datetime' =>
            'datetime',

        'metrics' =>
            'array',

        'recipients' =>
            'array',

        'generated_at' =>
            'datetime',

        'sent_at' =>
            'datetime',
    ];
}