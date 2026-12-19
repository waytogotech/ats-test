<?php

namespace App\Models\Audit;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AtsAuditLog extends Model
{
    use HasFactory;

    protected $table = 'ats_audit_logs';

    protected $fillable = [
        'organization_id',
        'module',
        'entity_type',
        'entity_id',
        'activity_logs',
    ];

    protected $casts = [
        'activity_logs' => 'array',
    ];
}