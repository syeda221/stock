<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        $role = Role::where('name', 'Warehouse Staff')->first();

        if ($role) {
            $permissionIds = \Spatie\Permission\Models\Permission::whereIn('name', [
                'stock-transfer-list',
                'stock-transfer-create',
            ])->pluck('id');

            if ($permissionIds->isNotEmpty()) {
                $role->permissions()->detach($permissionIds);
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Intentionally left empty: stock transfer access must be granted explicitly.
    }
};
