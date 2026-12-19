<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Role;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

class RolePermissionSeeder extends Seeder
{
    public function run(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $permissions = [
            'users.view',
            'users.create',
            'users.edit',
            'users.delete',
            'users.assign_role',

            'roles.view',
            'roles.create',
            'roles.edit',
            'roles.delete',
            'roles.assign_permissions',

            'permissions.view',

            'settings.view',
            'settings.edit',

            'departments.view',
            'departments.create',
            'departments.edit',
            'departments.delete',
        ];

        foreach ($permissions as $permission) {
            Permission::firstOrCreate([
                'name' => $permission,
                'guard_name' => 'web',
            ]);
        }

        $superAdmin = Role::firstOrCreate(
            ['name' => 'super-admin'],
            [
                'guard_name' => 'web',
                'parent_id' => null,
                'level' => 1,
            ]
        );

        $admin = Role::firstOrCreate(
            ['name' => 'admin'],
            [
                'guard_name' => 'web',
                'parent_id' => $superAdmin->id,
                'level' => 2,
            ]
        );

        $recruiter = Role::firstOrCreate(
            ['name' => 'recruiter'],
            [
                'guard_name' => 'web',
                'parent_id' => $admin->id,
                'level' => 3,
            ]
        );

        $hiringManager = Role::firstOrCreate(
            ['name' => 'hiring-manager'],
            [
                'guard_name' => 'web',
                'parent_id' => $admin->id,
                'level' => 3,
            ]
        );

        $interviewer = Role::firstOrCreate(
            ['name' => 'interviewer'],
            [
                'guard_name' => 'web',
                'parent_id' => $hiringManager->id,
                'level' => 4,
            ]
        );

        $superAdmin->syncPermissions($permissions);
        $admin->syncPermissions($permissions);

        $recruiter->syncPermissions([
            'users.view',
        ]);

        $hiringManager->syncPermissions([]);

        $interviewer->syncPermissions([]);
    }
}
