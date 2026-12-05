<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OutboundProductStockTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_stock_lists_batches_marked_for_expired_sale(): void
    {
        $categoryId = DB::table('product_categories')->insertGetId(['name' => 'Category']);
        $groupId = DB::table('product_groups')->insertGetId(['name' => 'Group']);
        $uomId = DB::table('uoms')->insertGetId(['name' => 'Each']);
        $packingTypeId = DB::table('packing_types')->insertGetId(['name' => 'Carton']);
        $warehouseId = DB::table('warehouses')->insertGetId(['name' => 'Main Warehouse']);
        $productId = DB::table('products')->insertGetId([
            'item_code' => 'TEST-001',
            'name' => 'Test Product',
            'product_category_id' => $categoryId,
            'product_group_id' => $groupId,
            'uom_id' => $uomId,
            'packing_type_id' => $packingTypeId,
            'pack_size' => 10,
        ]);
        $stockInId = DB::table('stock_ins')->insertGetId([
            'source_type' => 'opening',
            'warehouse_id' => $warehouseId,
        ]);

        $allowedExpiredBatchId = DB::table('stock_in_items')->insertGetId([
            'stock_in_id' => $stockInId,
            'product_id' => $productId,
            'warehouse_id' => $warehouseId,
            'quality_clearance' => 'approved',
            'expiry_date' => now()->subDay()->toDateString(),
            'units_received' => 10,
            'pack_size_snapshot' => 10,
            'total_quantity' => 100,
            'balance_quantity' => 100,
            'allow_expired_sale' => true,
        ]);

        DB::table('stock_in_items')->insert([
            'stock_in_id' => $stockInId,
            'product_id' => $productId,
            'warehouse_id' => $warehouseId,
            'quality_clearance' => 'approved',
            'expiry_date' => now()->subDay()->toDateString(),
            'units_received' => 10,
            'pack_size_snapshot' => 10,
            'total_quantity' => 100,
            'balance_quantity' => 100,
            'allow_expired_sale' => false,
        ]);

        $response = $this->withoutMiddleware()
            ->getJson(route('outbound.product.stock', $productId).'?outbound_type=customer');

        $response->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.total_stock', 10)
            ->assertJsonPath('0.batches.0.id', $allowedExpiredBatchId);
    }
}
