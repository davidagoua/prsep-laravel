<?php

namespace Database\Seeders;

use App\Enums\Permission;
use App\Enums\Role;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission as PermissionModel;
use Spatie\Permission\Models\Role as RoleModel;
use Spatie\Permission\PermissionRegistrar;

class RoleSeeder extends Seeder
{
    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (Role::cases() as $role) {
            RoleModel::findOrCreate($role->value, 'web');
        }

        // Droits par défaut à la création seulement : un réglage fait par l'administrateur n'est jamais écrasé.
        foreach (Permission::cases() as $permission) {
            if (PermissionModel::where('name', $permission->value)->where('guard_name', 'web')->exists()) {
                continue;
            }
            PermissionModel::create(['name' => $permission->value, 'guard_name' => 'web']);
            foreach ($permission->defaultRoles() as $role) {
                RoleModel::findByName($role->value, 'web')->givePermissionTo($permission->value);
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
