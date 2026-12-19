<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\AssignPermissionRequest;
use App\Http\Requests\StoreRoleRequest;
use App\Http\Requests\UpdateRoleRequest;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use App\Services\AuditLogService;
use App\Services\AtsNotificationService;

class RoleController extends Controller
{
    public function hierarchy(Request $request)
    {
        abort_unless(
            $request->user()->can('roles.view'),
            403
        );

        $organizationId = $request->user()->organization_id;

        /*
        |--------------------------------------------------------------------------
        | Load complete role hierarchy
        |--------------------------------------------------------------------------
        */
        $roles = Role::query()
            ->with('childrenRecursive')
            ->whereNull('parent_id')
            ->orderBy('level')
            ->orderBy('name')
            ->get();

        /*
        |--------------------------------------------------------------------------
        | Collect all role IDs from complete hierarchy
        |--------------------------------------------------------------------------
        */
        $allRoleIds = $this->collectRoleIds($roles);

        /*
        |--------------------------------------------------------------------------
        | Load organization users with departments and roles
        |--------------------------------------------------------------------------
        */
        $users = User::query()
            ->select([
                'id',
                'organization_id',
                'created_by',
                'first_name',
                'last_name',
                'email',
                'mobile_country_code',
                'mobile_number',
                'avatar',
                'status',
                'email_verified_at',
                'mobile_verified_at',
                'created_at',
                'updated_at',
            ])
            ->where('organization_id', $organizationId)
            ->whereHas('roles', function ($query) use ($allRoleIds) {
                $query->whereIn('roles.id', $allRoleIds);
            })
            ->with([
                'departments' => function ($query) {
                    $query->select([
                        'departments.id',
                        'departments.name',
                    ]);
                },

                'roles' => function ($query) use ($allRoleIds) {
                    $query
                        ->select([
                            'roles.id',
                            'roles.name',
                            'roles.parent_id',
                            'roles.level',
                        ])
                        ->whereIn('roles.id', $allRoleIds)
                        ->orderBy('roles.level')
                        ->orderBy('roles.name');
                },

                'creator' => function ($query) {
                    $query->select([
                        'id',
                        'first_name',
                        'last_name',
                        'email',
                    ]);
                },
            ])
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get();

        /*
        |--------------------------------------------------------------------------
        | Group users by assigned role ID
        |--------------------------------------------------------------------------
        */
        $usersByRole = [];

        foreach ($users as $user) {
            foreach ($user->roles as $assignedRole) {
                $usersByRole[$assignedRole->id][] =
                    $this->formatHierarchyUser($user);
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Format role tree and attach users
        |--------------------------------------------------------------------------
        */
        $hierarchy = $roles
            ->map(function (Role $role) use ($usersByRole) {
                return $this->formatRoleHierarchy(
                    $role,
                    $usersByRole
                );
            })
            ->values();

        return response()->json([
            'status' => 200,
            'message' => 'Role hierarchy fetched successfully.',
            'data' => [
                'roles' => $hierarchy,
            ],
        ]);
    }

    /**
     * Recursively collect role IDs.
     */
    private function collectRoleIds(
        Collection $roles
    ): array {
        $roleIds = [];

        foreach ($roles as $role) {
            $roleIds[] = (int) $role->id;

            if (
                $role->relationLoaded('childrenRecursive') &&
                $role->childrenRecursive->isNotEmpty()
            ) {
                $roleIds = array_merge(
                    $roleIds,
                    $this->collectRoleIds(
                        $role->childrenRecursive
                    )
                );
            }
        }

        return array_values(
            array_unique($roleIds)
        );
    }

    /**
     * Format complete role hierarchy recursively.
     */
    private function formatRoleHierarchy(
        Role $role,
        array $usersByRole
    ): array {
        $children = $role->relationLoaded('childrenRecursive')
            ? $role->childrenRecursive
            : collect();

        $users = collect(
            $usersByRole[$role->id] ?? []
        )->values();

        return [
            'id' => $role->id,
            'name' => $role->name,
            'guard_name' => $role->guard_name,
            'parent_id' => $role->parent_id,
            'level' => $role->level,

            'users_count' => $users->count(),

            'users' => $users,

            'children_count' => $children->count(),

            'children' => $children
                ->map(function (Role $child) use ($usersByRole) {
                    return $this->formatRoleHierarchy(
                        $child,
                        $usersByRole
                    );
                })
                ->values(),
        ];
    }

    /**
     * Format user details shown under a role.
     */
    private function formatHierarchyUser(User $user): array
    {
        return [
            'id' => $user->id,

            'name' => $user->full_name,
            'full_name' => $user->full_name,

            'first_name' => $user->first_name,
            'last_name' => $user->last_name,

            'email' => $user->email,

            'mobile_country_code' =>
                $user->mobile_country_code,

            'mobile_number' =>
                $user->mobile_number,

            'full_mobile_number' =>
                trim(
                    ($user->mobile_country_code ?? '') .
                    ' ' .
                    ($user->mobile_number ?? '')
                ),

            'avatar' => $user->avatar,
            'avatar_url' => $user->avatar_url,

            'status' => $user->status,

            'email_verified_at' =>
                $user->email_verified_at,

            'mobile_verified_at' =>
                $user->mobile_verified_at,

            'created_by' => $user->created_by,

            'creator' => $user->creator
                ? [
                    'id' => $user->creator->id,
                    'name' => $user->creator->full_name,
                    'email' => $user->creator->email,
                ]
                : null,

            'departments' => $user->departments
                ->map(function ($department) {
                    return [
                        'id' => $department->id,
                        'name' => $department->name,
                    ];
                })
                ->values(),

            'roles' => $user->roles
                ->map(function ($role) {
                    return [
                        'id' => $role->id,
                        'name' => $role->name,
                        'parent_id' => $role->parent_id,
                        'level' => $role->level,
                    ];
                })
                ->values(),

            'created_at' => $user->created_at,
            'updated_at' => $user->updated_at,
        ];
    }

    public function index(Request $request)
    {
        abort_unless(
            $request->user()->can('roles.view'),
            403
        );

        $roles = Role::query()
            ->with([
                'permissions',
                'parent',
                'children',
            ])
            ->orderBy('level')
            ->orderBy('name')
            ->get();

        return response()->json([
            'roles' => $roles,
        ]);
    }
    
    private function formatUserTree(
    $user,
    $childrenByParent,
    array $visitedUserIds = [],
    int $currentDepth = 0,
    int $maximumDepth = 10
): array {
    $userId = (int) $user->id;

    /*
    |--------------------------------------------------------------------------
    | Prevent circular hierarchy
    |--------------------------------------------------------------------------
    */
    if (in_array($userId, $visitedUserIds, true)) {
        return [
            'id' => $userId,
            'name' => $user->full_name,
            'full_name' => $user->full_name,
            'email' => $user->email,
            'circular_reference' => true,
            'children_count' => 0,
            'children' => [],
        ];
    }

    $visitedUserIds[] = $userId;

    /*
    |--------------------------------------------------------------------------
    | Prevent excessively deep hierarchy
    |--------------------------------------------------------------------------
    */
    if ($currentDepth >= $maximumDepth) {
        $children = collect();
    } else {
        $children = $childrenByParent->get(
            $userId,
            collect()
        );
    }

    return [
        'id' => $user->id,

        'name' => $user->full_name,
        'full_name' => $user->full_name,

        'first_name' => $user->first_name,
        'last_name' => $user->last_name,

        'email' => $user->email,

        'mobile_country_code' =>
            $user->mobile_country_code,

        'mobile_number' =>
            $user->mobile_number,

        'full_mobile_number' => trim(
            ($user->mobile_country_code ?? '') .
            ' ' .
            ($user->mobile_number ?? '')
        ),

        'avatar' => $user->avatar,
        'avatar_url' => $user->avatar_url,

        'status' => $user->status,

        'email_verified_at' =>
            $user->email_verified_at,

        'mobile_verified_at' =>
            $user->mobile_verified_at,

        'created_by' => $user->created_by,

        'departments' => $user->departments
            ->map(function ($department) {
                return [
                    'id' => $department->id,
                    'name' => $department->name,
                ];
            })
            ->values(),

        'roles' => $user->roles
            ->map(function ($assignedRole) {
                return [
                    'id' => $assignedRole->id,
                    'name' => $assignedRole->name,
                    'guard_name' =>
                        $assignedRole->guard_name,
                    'parent_id' =>
                        $assignedRole->parent_id,
                    'level' =>
                        $assignedRole->level,
                ];
            })
            ->values(),

        'children_count' => $children->count(),

        'children' => $children
            ->map(function ($child) use (
                $childrenByParent,
                $visitedUserIds,
                $currentDepth,
                $maximumDepth
            ) {
                return $this->formatUserTree(
                    $child,
                    $childrenByParent,
                    $visitedUserIds,
                    $currentDepth + 1,
                    $maximumDepth
                );
            })
            ->values(),

        'created_at' => $user->created_at,
        'updated_at' => $user->updated_at,
    ];
}

    public function store(StoreRoleRequest $request)
    {
        $role = Role::create([
            'name' => $request->name,
            'guard_name' => 'web',
            'parent_id' => $request->parent_id,
            'level' => $request->level,
        ]);

        AuditLogService::log(
            module: 'roles',
            entityType: 'role',
            entityId: $role->id,
            action: 'created',
            actor: $request->user(),
            data: [
                'role' => [
                    'id' => $role->id,
                    'name' => $role->name,
                    'guard_name' => $role->guard_name,
                    'parent_id' => $role->parent_id,
                    'level' => $role->level,
                ],
            ],
            organizationId: $request->user()->organization_id ?? 1
        );

        return response()->json([
            'message' => 'Role created successfully.',
            'role' => $role->load(
                'parent',
                'children'
            ),
        ], 201);
    }

  public function show(Request $request, Role $role)
{
    abort_unless(
        $request->user()->can('roles.view'),
        403
    );

    $role->load('permissions');

    $organizationId = $request->user()->organization_id;

    /*
    |--------------------------------------------------------------------------
    | Get direct users assigned to selected role
    |--------------------------------------------------------------------------
    */
    $directUserIds = \App\Models\User::query()
        ->where('organization_id', $organizationId)
        ->whereHas('roles', function ($query) use ($role) {
            $query->where('roles.id', $role->id);
        })
        ->pluck('id')
        ->map(fn ($id) => (int) $id)
        ->values()
        ->toArray();

    /*
    |--------------------------------------------------------------------------
    | Load all organization users only once
    |--------------------------------------------------------------------------
    */
    $allUsers = \App\Models\User::query()
        ->select([
            'id',
            'organization_id',
            'created_by',
            'first_name',
            'last_name',
            'email',
            'mobile_country_code',
            'mobile_number',
            'avatar',
            'status',
            'email_verified_at',
            'mobile_verified_at',
            'created_at',
            'updated_at',
        ])
        ->where('organization_id', $organizationId)
        ->with([
            'departments:id,name',

            'roles' => function ($query) {
                $query->select([
                    'roles.id',
                    'roles.name',
                    'roles.guard_name',
                    'roles.parent_id',
                    'roles.level',
                ]);
            },
        ])
        ->orderBy('first_name')
        ->orderBy('last_name')
        ->get();

    /*
    |--------------------------------------------------------------------------
    | Group users by created_by
    |--------------------------------------------------------------------------
    */
    $childrenByParent = $allUsers
        ->groupBy(function ($user) {
            return $user->created_by !== null
                ? (int) $user->created_by
                : 0;
        });

    $usersById = $allUsers->keyBy('id');

    /*
    |--------------------------------------------------------------------------
    | Build hierarchy only from users assigned to selected role
    |--------------------------------------------------------------------------
    */
    $formattedUsers = collect($directUserIds)
        ->map(function ($userId) use (
            $usersById,
            $childrenByParent
        ) {
            $user = $usersById->get($userId);

            if (! $user) {
                return null;
            }

            return $this->formatUserTree(
                $user,
                $childrenByParent,
                [],
                0,
                10
            );
        })
        ->filter()
        ->values();

    $auditLog = null;

    if (
        $request->user()->hasRole(
            'super-admin'
        )
    ) {
        $auditLog =
            AuditLogService::getEntityLog(
                organizationId:
                    $organizationId
                    ?? 1,

                module:
                    'roles',

                entityType:
                    'role',

                entityId:
                    $role->id
            );
    }

    return response()->json([
        'role' => [
            'id' => $role->id,
            'name' => $role->name,
            'guard_name' => $role->guard_name,
            'parent_id' => $role->parent_id,
            'level' => $role->level,
            'permissions' => $role->permissions,

            'users_count' => $formattedUsers->count(),
            'users' => $formattedUsers,
        ],
        'audit_log' => $auditLog,
    ]);
}

private function formatRoleUser($user): array
{
    return [
        'id' => $user->id,

        'name' => $user->full_name,
        'full_name' => $user->full_name,

        'first_name' => $user->first_name,
        'last_name' => $user->last_name,

        'email' => $user->email,

        'mobile_country_code' => $user->mobile_country_code,
        'mobile_number' => $user->mobile_number,

        'full_mobile_number' => trim(
            ($user->mobile_country_code ?? '') . ' ' .
            ($user->mobile_number ?? '')
        ),

        'avatar' => $user->avatar,
        'avatar_url' => $user->avatar_url,

        'status' => $user->status,

        'email_verified_at' => $user->email_verified_at,
        'mobile_verified_at' => $user->mobile_verified_at,

        'created_by' => $user->created_by,

        'creator' => $user->creator
            ? [
                'id' => $user->creator->id,
                'name' => $user->creator->full_name,
                'email' => $user->creator->email,
            ]
            : null,

        'departments' => $user->departments
            ->map(function ($department) {
                return [
                    'id' => $department->id,
                    'name' => $department->name,
                ];
            })
            ->values(),

        'roles' => $user->roles
            ->map(function ($assignedRole) {
                return [
                    'id' => $assignedRole->id,
                    'name' => $assignedRole->name,
                    'guard_name' => $assignedRole->guard_name,
                    'parent_id' => $assignedRole->parent_id,
                    'level' => $assignedRole->level,
                ];
            })
            ->values(),

        'children_count' => $user->childrenRecursive->count(),

        'children' => $user->childrenRecursive
            ->map(function ($child) {
                return $this->formatRoleUser($child);
            })
            ->values(),

        'created_at' => $user->created_at,
        'updated_at' => $user->updated_at,
    ];
}

    public function update(
        UpdateRoleRequest $request,
        Role $role
        
         ) {
        if (
            in_array(
                $role->name,
                ['super-admin'],
                true
            )
        ) {
            return response()->json([
                'message' =>
                    'System role cannot be updated.',
            ], 422);
        }

        if (
            (int) $request->parent_id ===
            (int) $role->id
        ) {
            return response()->json([
                'message' =>
                    'A role cannot be its own parent.',
            ], 422);
        }

        $auditOldState = [
            'name' => $role->name,
            'parent_id' => $role->parent_id,
            'level' => $role->level,
        ];

        $role->update([
            'name' => $request->name,
            'parent_id' => $request->parent_id,
            'level' => $request->level,
        ]);

        $auditFreshRole = $role->fresh();

        $auditNewState = [
            'name' => $auditFreshRole->name,
            'parent_id' => $auditFreshRole->parent_id,
            'level' => $auditFreshRole->level,
        ];

        $changedFields = [];

        foreach ($auditNewState as $field => $newValue) {
            $oldValue = $auditOldState[$field] ?? null;

            if ($oldValue !== $newValue) {
                $changedFields[$field] = [
                    'old' => $oldValue,
                    'new' => $newValue,
                ];
            }
        }

        if (! empty($changedFields)) {
            AuditLogService::log(
                module: 'roles',
                entityType: 'role',
                entityId: $auditFreshRole->id,
                action: 'updated',
                actor: $request->user(),
                data: [
                    'role' => [
                        'id' => $auditFreshRole->id,
                        'name' => $auditFreshRole->name,
                        'guard_name' => $auditFreshRole->guard_name,
                        'parent_id' => $auditFreshRole->parent_id,
                        'level' => $auditFreshRole->level,
                    ],
                    'changed_fields' => $changedFields,
                ],
                organizationId: $request->user()->organization_id ?? 1
            );
        

            $roleUserIds = User::query()
                ->where(
                    'organization_id',
                    $request->user()->organization_id ?? 1
                )
                ->whereHas('roles', function ($query) use ($auditFreshRole) {
                    $query->where(
                        'roles.id',
                        $auditFreshRole->id
                    );
                })
                ->where(
                    'id',
                    '!=',
                    $request->user()->id
                )
                ->pluck('id')
                ->map(
                    fn ($id) =>
                        (int) $id
                )
                ->unique()
                ->values()
                ->toArray();

            if (! empty($roleUserIds)) {
                AtsNotificationService::sendToUsers(
                    userIds: $roleUserIds,

                    module: 'roles',

                    process: 'role_updated',

                    type: 'role_updated',

                    title: 'Role Updated',

                    message:
                        'Your assigned role "' .
                        $auditFreshRole->name .
                        '" has been updated.',

                    entityType: 'role',

                    entityId: $auditFreshRole->id,

                    data: [
                        'role_id' =>
                            $auditFreshRole->id,

                        'role_name' =>
                            $auditFreshRole->name,

                        'changed_fields' =>
                            $changedFields,
                    ],

                    redirectData: [
                        'module' =>
                            'role_permission',

                        'screen' =>
                            'role_preview',

                        'role_id' =>
                            $auditFreshRole->id,
                    ],

                    organizationId:
                        $request->user()->organization_id
                        ?? 1,

                    createdBy:
                        $request->user()->id
                );
            }
        }

        return response()->json([
            'message' => 'Role updated successfully.',

            'role' => $role
                ->fresh()
                ->load(
                    'permissions',
                    'parent',
                    'children'
                ),
        ]);
    }

    public function destroy(
        Request $request,
        Role $role
    ) {
        abort_unless(
            $request->user()->can('roles.delete'),
            403
        );

        if (
            in_array(
                $role->name,
                ['super-admin', 'admin'],
                true
            )
        ) {
            return response()->json([
                'message' =>
                    'System role cannot be deleted.',
            ], 422);
        }

        if ($role->users()->count() > 0) {
            return response()->json([
                'message' =>
                    'Role has assigned users. Remove users first.',
            ], 422);
        }

        if ($role->children()->exists()) {
            return response()->json([
                'message' =>
                    'Role has child roles. Remove or move child roles first.',
            ], 422);
        }

        $role->load('permissions');

        $auditDeletedRole = [
            'id' => $role->id,
            'name' => $role->name,
            'guard_name' => $role->guard_name,
            'parent_id' => $role->parent_id,
            'level' => $role->level,
            'permissions' => $role->permissions
                ->pluck('name')
                ->sort()
                ->values()
                ->toArray(),
        ];

        $role->delete();

        AuditLogService::log(
            module: 'roles',
            entityType: 'role',
            entityId: $auditDeletedRole['id'],
            action: 'deleted',
            actor: $request->user(),
            data: [
                'role' => $auditDeletedRole,
            ],
            organizationId: $request->user()->organization_id ?? 1
        );

        return response()->json([
            'message' => 'Role deleted successfully.',
        ]);
    }

    public function syncPermissions(
        AssignPermissionRequest $request,
        Role $role
    ) {
        if ($role->name === 'super-admin') {
            return response()->json([
                'message' =>
                    'Super admin permissions cannot be changed.',
            ], 422);
        }

        $oldPermissions = $role->permissions()
            ->pluck('name')
            ->sort()
            ->values()
            ->toArray();

        $role->syncPermissions(
            $request->permissions
        );

        $auditFreshRole = $role->fresh()
            ->load('permissions');

        $newPermissions = $auditFreshRole->permissions
            ->pluck('name')
            ->sort()
            ->values()
            ->toArray();

        if ($oldPermissions !== $newPermissions) {
            AuditLogService::log(
                module: 'roles',
                entityType: 'role',
                entityId: $auditFreshRole->id,
                action: 'permissions_synced',
                actor: $request->user(),
                data: [
                    'role' => [
                        'id' => $auditFreshRole->id,
                        'name' => $auditFreshRole->name,
                        'guard_name' => $auditFreshRole->guard_name,
                        'parent_id' => $auditFreshRole->parent_id,
                        'level' => $auditFreshRole->level,
                    ],
                    'changed_fields' => [
                        'permissions' => [
                            'old' => $oldPermissions,
                            'new' => $newPermissions,
                        ],
                    ],
                ],
                organizationId: $request->user()->organization_id ?? 1
            );
        

            $roleUserIds = User::query()
                ->where(
                    'organization_id',
                    $request->user()->organization_id ?? 1
                )
                ->whereHas('roles', function ($query) use ($auditFreshRole) {
                    $query->where(
                        'roles.id',
                        $auditFreshRole->id
                    );
                })
                ->where(
                    'id',
                    '!=',
                    $request->user()->id
                )
                ->pluck('id')
                ->map(
                    fn ($id) =>
                        (int) $id
                )
                ->unique()
                ->values()
                ->toArray();

            if (! empty($roleUserIds)) {
                AtsNotificationService::sendToUsers(
                    userIds: $roleUserIds,

                    module: 'roles',

                    process: 'role_permissions_updated',

                    type: 'role_permissions_updated',

                    title: 'Permissions Updated',

                    message:
                        'Permissions for your assigned role "' .
                        $auditFreshRole->name .
                        '" have been updated.',

                    entityType: 'role',

                    entityId: $auditFreshRole->id,

                    data: [
                        'role_id' =>
                            $auditFreshRole->id,

                        'role_name' =>
                            $auditFreshRole->name,

                        'old_permissions' =>
                            $oldPermissions,

                        'new_permissions' =>
                            $newPermissions,
                    ],

                    redirectData: [
                        'module' =>
                            'role_permission',

                        'screen' =>
                            'role_permissions',

                        'role_id' =>
                            $auditFreshRole->id,
                    ],

                    organizationId:
                        $request->user()->organization_id
                        ?? 1,

                    createdBy:
                        $request->user()->id
                );
            }
        }

        return response()->json([
            'message' =>
                'Permissions assigned successfully.',

            'role' => $role
                ->fresh()
                ->load('permissions'),
        ]);
    }
}
