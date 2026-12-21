<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Spatie\Permission\Models\Role;
use Spatie\Permission\Models\Permission;

class RoleController extends Controller
{
    public function index()
    {
        $roles = Role::with('permissions')->get();
        return view('roles.index', compact('roles'));
    }

    public function create()
    {
        $permissions = Permission::all();
        $groupedPermissions = $this->groupPermissions($permissions);
        return view('roles.create', compact('permissions', 'groupedPermissions'));
    }

    public function store(Request $request)
    {
        $request->validate([
            'name' => 'required|unique:roles,name',
            'permissions' => 'array',
            'permissions.*' => 'exists:permissions,name',
        ]);

        $role = Role::create(['name' => $request->name]);
        if ($request->has('permissions')) {
            $role->syncPermissions($request->permissions);
        }

        app()[\Spatie\Permission\PermissionRegistrar::class]->forgetCachedPermissions();

        return redirect()->route('roles.index')->with('success', 'Role created successfully.');
    }

    public function edit(Role $role)
    {
        $permissions = Permission::all();
        $groupedPermissions = $this->groupPermissions($permissions);
        $rolePermissions = $role->permissions->pluck('name')->toArray();
        return view('roles.edit', compact('role', 'permissions', 'groupedPermissions', 'rolePermissions'));
    }

    public function update(Request $request, Role $role)
    {
        $request->validate([
            'name' => 'required|unique:roles,name,' . $role->id,
            'permissions' => 'array',
            'permissions.*' => 'exists:permissions,name',
        ]);

        if ($role->name === 'Super Admin') {
            $role->syncPermissions(Permission::all());
        } else {
            $role->update(['name' => $request->name]);
            $role->syncPermissions($request->permissions ?? []);
        }

        app()[\Spatie\Permission\PermissionRegistrar::class]->forgetCachedPermissions();

        return redirect()->route('roles.index')->with('success', 'Role updated successfully.');
    }

    public function destroy(Role $role)
    {
        if ($role->name === 'Super Admin') {
            return redirect()->route('roles.index')->with('error', 'Cannot delete Super Admin role.');
        }

        $role->delete();

        app()[\Spatie\Permission\PermissionRegistrar::class]->forgetCachedPermissions();

        return redirect()->route('roles.index')->with('success', 'Role deleted successfully.');
    }

    private function groupPermissions($permissions)
    {
        $grouped = [];
        foreach ($permissions as $p) {
            $name = $p->name;

            if (str_starts_with($name, 'report-')) {
                $module = 'Reports & Analytics';
            } elseif (str_starts_with($name, 'dashboard-')) {
                $module = 'Dashboard';
            } elseif (str_starts_with($name, 'inbound-')) {
                $module = 'Inbound Management';
            } elseif (str_starts_with($name, 'outbound-')) {
                $module = 'Outbound Management';
            } elseif (str_starts_with($name, 'opening-stock-')) {
                $module = 'Opening Stock';
            } elseif (str_starts_with($name, 'stock-transfer-')) {
                $module = 'Stock Transfers';
            } elseif (str_starts_with($name, 'qc-')) {
                $module = 'Quality Control (QC)';
            } elseif (str_starts_with($name, 'expiry-')) {
                $module = 'Expiry & Sale Controls';
            } elseif (str_starts_with($name, 'product-')) {
                $module = 'Products Catalog';
            } elseif (str_starts_with($name, 'uom-') || str_starts_with($name, 'packing-type-')) {
                $module = 'Master Data (UOM & Packing)';
            } elseif (str_starts_with($name, 'warehouse-')) {
                $module = 'Warehouses';
            } elseif (
                str_starts_with($name, 'vendor-') ||
                str_starts_with($name, 'customer-') ||
                str_starts_with($name, 'transporter-') ||
                str_starts_with($name, 'arrived-from-')
            ) {
                $module = 'Parties & Logistics';
            } elseif (
                str_starts_with($name, 'user-') ||
                str_starts_with($name, 'role-') ||
                str_starts_with($name, 'shift-') ||
                str_starts_with($name, 'login-log-')
            ) {
                $module = 'Security & Administration';
            } else {
                $module = 'General';
            }

            $grouped[$module][] = $p;
        }
        return $grouped;
    }
}
