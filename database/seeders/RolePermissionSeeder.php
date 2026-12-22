<?php

namespace Database\Seeders;

use App\Support\PermissionCatalog;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

class RolePermissionSeeder extends Seeder
{
    public function run(): void
    {
        // Reset cached roles and permissions
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        // Roles are created per business, in BusinessController.
        foreach (PermissionCatalog::names() as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => PermissionCatalog::GUARD]);
        }
    }
}
