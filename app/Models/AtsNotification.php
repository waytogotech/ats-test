<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AtsNotification extends Model
{
    protected $table =
        'ats_notifications';

    protected $fillable = [
        'organization_id',

        'user_id',

        'created_by',

        'module',

        'process',

        'type',

        'title',

        'message',

        'entity_type',

        'entity_id',

        'data',

        'redirect_data',

        'is_read',

        'read_at',
    ];

    protected $casts = [
        'organization_id' =>
            'integer',

        'user_id' =>
            'integer',

        'created_by' =>
            'integer',

        'entity_id' =>
            'integer',

        'data' =>
            'array',

        'redirect_data' =>
            'array',

        'is_read' =>
            'boolean',

        'read_at' =>
            'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(
            User::class,
            'user_id'
        );
    }

    public function creator()
    {
        return $this->belongsTo(
            User::class,
            'created_by'
        );
    }
}