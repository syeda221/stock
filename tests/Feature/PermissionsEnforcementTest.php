<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Vendor;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class PermissionsEnforcementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function makeUserWithPermissions(array $permissions): User
    {
        $role = Role::create(['name' => 'CustomRole_' . uniqid()]);
        $role->syncPermissions($permissions);

        $user = User::factory()->create([
            'is_active' => true,
            'shift_id' => null,
        ]);
        $user->assignRole($role);

        return $user;
    }

    public function test_user_with_only_vendor_list_cannot_create_edit_or_delete_vendors(): void
    {
        $user = $this->makeUserWithPermissions(['vendor-list']);
        $vendor = Vendor::create(['name' => 'Acme Supply', 'status' => 1]);

        $this->actingAs($user)
            ->get(route('vendor.index'))
            ->assertOk()
            ->assertDontSee('+ Add Vendor')
            ->assertDontSee(route('vendor.edit', $vendor->id))
            ->assertDontSee(route('vendor.destroy', $vendor->id));

        $this->actingAs($user)->get(route('vendor.create'))->assertForbidden();
        $this->actingAs($user)->post(route('vendor.store'), ['name' => 'Blocked Vendor', 'status' => 1])->assertForbidden();
        $this->actingAs($user)->get(route('vendor.edit', $vendor))->assertForbidden();
        $this->actingAs($user)->put(route('vendor.update', $vendor), ['name' => 'Updated', 'status' => 1])->assertForbidden();
        $this->actingAs($user)->delete(route('vendor.destroy', $vendor))->assertForbidden();

        $this->assertDatabaseMissing('vendors', ['name' => 'Blocked Vendor']);
    }

    public function test_user_with_vendor_create_can_create_vendor_but_not_edit_or_delete(): void
    {
        $user = $this->makeUserWithPermissions(['vendor-list', 'vendor-create']);
        $vendor = Vendor::create(['name' => 'Existing Vendor', 'status' => 1]);

        $this->actingAs($user)
            ->get(route('vendor.index'))
            ->assertOk()
            ->assertSee('+ Add Vendor')
            ->assertDontSee(route('vendor.edit', $vendor->id));

        $this->actingAs($user)->get(route('vendor.create'))->assertOk();
        $this->actingAs($user)->post(route('vendor.store'), ['name' => 'Allowed Vendor', 'status' => 1])->assertRedirect(route('vendor.index'));
        $this->assertDatabaseHas('vendors', ['name' => 'Allowed Vendor']);

        $this->actingAs($user)->get(route('vendor.edit', $vendor))->assertForbidden();
        $this->actingAs($user)->delete(route('vendor.destroy', $vendor))->assertForbidden();
    }

    public function test_user_without_permissions_is_blocked_from_all_module_routes(): void
    {
        $user = $this->makeUserWithPermissions([]);

        $protectedGetRoutes = [
            'uom.index', 'uom.create',
            'packing-type.index', 'packing-type.create',
            'product-category.index', 'product-category.create',
            'product-group.index', 'product-group.create',
            'product.index', 'product.create', 'product.wizard', 'product.import', 'product.export',
            'warehouse.index', 'warehouse.create', 'warehouse.details',
            'vendor.index', 'vendor.create',
            'customer.index', 'customer.create',
            'transporter.index', 'transporter.create',
            'arrived-from.index', 'arrived-from.create',
            'opening-stock.index', 'opening-stock.create', 'opening-stock.import',
            'inbound.index', 'inbound.create', 'inbound.import',
            'outbound.index', 'outbound.create', 'outbound.import',
            'qc.index',
            'expiry.index',
            'stock-transfers.index', 'stock-transfers.log',
            'reports.inbound', 'reports.outbound', 'reports.warehouse-stock',
            'reports.warehouse-capacity', 'reports.all-stocks', 'reports.stock-ledger',
            'users.index', 'users.create',
            'roles.index', 'roles.create',
            'shifts.index',
            'login-logs.index',
        ];

        foreach ($protectedGetRoutes as $routeName) {
            $this->actingAs($user)
                ->get(route($routeName))
                ->assertForbidden();
        }
    }

    public function test_user_without_dashboard_view_is_redirected_to_first_allowed_module(): void
    {
        $user = $this->makeUserWithPermissions(['vendor-list']);

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertRedirect(route('vendor.index'));
    }

    public function test_super_admin_can_access_all_routes(): void
    {
        $admin = User::where('email', 'admin@admin.com')->firstOrFail();

        $this->actingAs($admin)->get(route('dashboard'))->assertOk();
        $this->actingAs($admin)->get(route('vendor.index'))->assertOk();
        $this->actingAs($admin)->get(route('vendor.create'))->assertOk();
        $this->actingAs($admin)->get(route('roles.index'))->assertOk();
        $this->actingAs($admin)->get(route('roles.create'))->assertOk();
    }

    public function test_stock_transfer_routes_require_valid_permission(): void
    {
        $noAccess = $this->makeUserWithPermissions([]);

        $this->actingAs($noAccess)->get(route('stock-transfers.index'))->assertForbidden();
        $this->actingAs($noAccess)->get(route('stock-transfers.log'))->assertForbidden();
        $this->actingAs($noAccess)->get(route('stock-transfers.available-spaces'))->assertForbidden();
        $this->actingAs($noAccess)->post(route('stock-transfers.store'))->assertForbidden();
        $this->actingAs($noAccess)->post(route('stock-transfers.store-multi'))->assertForbidden();

        $listOnly = $this->makeUserWithPermissions(['stock-transfer-list']);

        $this->actingAs($listOnly)
            ->get(route('stock-transfers.index'))
            ->assertOk()
            ->assertSee('view-only access')
            ->assertDontSee('Confirm &amp; Transfer', false);

        $this->actingAs($listOnly)->get(route('stock-transfers.log'))->assertOk();
        $this->actingAs($listOnly)->get(route('stock-transfers.available-spaces'))->assertOk();
        $this->actingAs($listOnly)->post(route('stock-transfers.store'))->assertForbidden();
        $this->actingAs($listOnly)->post(route('stock-transfers.store-multi'))->assertForbidden();
    }

    public function test_role_permission_grouping_categorizes_all_permissions_cleanly(): void
    {
        $admin = User::where('email', 'admin@admin.com')->firstOrFail();

        $response = $this->actingAs($admin)->get(route('roles.create'));
        $response->assertOk();

        $grouped = $response->viewData('groupedPermissions');
        $this->assertArrayNotHasKey('General', $grouped);
        $this->assertArrayNotHasKey('List', $grouped);
        $this->assertArrayNotHasKey('Create', $grouped);
        $this->assertArrayNotHasKey('Edit', $grouped);
        $this->assertArrayNotHasKey('Delete', $grouped);
        $this->assertArrayHasKey('Parties & Logistics', $grouped);
        $this->assertArrayHasKey('Reports & Analytics', $grouped);

        $reportPermNames = collect($grouped['Reports & Analytics'])->pluck('name')->all();
        $this->assertContains('report-inbound', $reportPermNames);
        $this->assertContains('report-outbound', $reportPermNames);
    }
}
