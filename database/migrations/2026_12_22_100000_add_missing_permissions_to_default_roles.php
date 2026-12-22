<?php

use App\Support\PermissionCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * Data migration: the default roles lacked permissions their own screens need. A Cashier
 * or Supervisor could not open a shift, list payment methods or list branches, a
 * Storekeeper could not receive goods, and only the owner could reach suppliers,
 * purchase orders, goods received notes and device groups.
 *
 * Creates every permission in the catalog and adds what is missing to the default roles
 * of every business. It never removes a permission and leaves custom roles alone.
 * Every grant is an insert-if-missing, so it is safe to re-run.
 */
return new class extends Migration
{
    /** Role names (lowercase) and what each is given. */
    private const GRANTS = [
        'cashier' => ['create shift', 'view payment methods', 'view-branches'],
        'supervisor' => ['create shift', 'view payment methods', 'view-branches'],
        'storekeeper' => ['view-branches', 'view grn', 'create grn'],
        'manager' => [
            'manage suppliers', 'manage purchase orders', 'view grn', 'create grn', 'approve grn',
            'view device groups', 'manage device groups', 'assign device to group',
        ],
    ];

    public function up(): void
    {
        $tables = config('permission.table_names');

        $permissionIds = [];
        foreach (PermissionCatalog::names() as $name) {
            $permissionIds[$name] = Permission::query()->firstOrCreate([
                'name' => $name,
                'guard_name' => PermissionCatalog::GUARD,
            ])->id;
        }

        foreach (self::GRANTS as $roleName => $names) {
            $roleIds = DB::table($tables['roles'])
                ->where('guard_name', PermissionCatalog::GUARD)
                ->whereNotNull(config('permission.column_names.team_foreign_key', 'business_id'))
                ->where(DB::raw('LOWER(name)'), $roleName)
                ->pluck('id');

            foreach ($roleIds as $roleId) {
                foreach ($names as $name) {
                    DB::table($tables['role_has_permissions'])->insertOrIgnore([
                        'permission_id' => $permissionIds[$name],
                        'role_id' => $roleId,
                    ]);
                }
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Non-destructive: roles and grants may have been edited by the business since.
    }
};
