<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RolePermissionSeeder extends Seeder
{
    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $permissions = [
            'appointments.create',
            'appointments.confirm',
            'appointments.check-in',
            'doctors.manage',
            'schedules.manage',
            'roles.manage',
            'patients.create',
            'patients.manage',
            'patients.view',
            'patients.restrictions.manage',
        ];

        foreach ($permissions as $permissionName) {
            Permission::firstOrCreate([
                'name' => $permissionName,
                'guard_name' => 'web',
            ]);
        }

        $rolePermissions = [
            'admin' => $permissions,
            'receptionist' => [
                'appointments.create',
                'appointments.confirm',
                'appointments.check-in',
                'patients.create',
                'patients.manage',
                'patients.view',
            ],
            'doctor' => [],
            'patient' => ['appointments.create'],
        ];

        foreach ($rolePermissions as $roleName => $grantedPermissions) {
            $role = Role::firstOrCreate([
                'name' => $roleName,
                'guard_name' => 'web',
            ]);
            $role->syncPermissions($grantedPermissions);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
