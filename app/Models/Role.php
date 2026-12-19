<?php

namespace App\Models;

use Spatie\Permission\Models\Role as SpatieRole;

class Role extends SpatieRole
{
    protected $fillable = [
        'name',
        'guard_name',
        'parent_id',
        'level',
    ];

    public function parent()
    {
        return $this->belongsTo(Role::class, 'parent_id');
    }

    public function children()
    {
        return $this->hasMany(Role::class, 'parent_id')
            ->orderBy('level')
            ->orderBy('name');
    }

    /**
     * Load all nested child roles recursively.
     */
    public function childrenRecursive()
    {
        return $this->children()
            ->with('childrenRecursive');
    }
}
