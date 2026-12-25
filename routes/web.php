<?php

use App\Http\Controllers\ArrivedFromController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ExpiryController;
use App\Http\Controllers\InboundController;
use App\Http\Controllers\OpeningStockController;
use App\Http\Controllers\OutboundController;
use App\Http\Controllers\PackingTypeController;
// use App\Http\Controllers\PalletTransferController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\ProductCategoryController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ProductGroupController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\QcStatusController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\TransporterController;
use App\Http\Controllers\UomController;
use App\Http\Controllers\VendorController;
use App\Http\Controllers\WarehouseController;
use Illuminate\Support\Facades\Route;

Route::get('/login', [LoginController::class, 'showLoginForm'])->name('login');
Route::post('/login', [LoginController::class, 'login'])->name('login.submit');

Route::middleware('auth')->group(function () {

    Route::post('/logout', [LoginController::class, 'logout'])->name('logout');

    // Self-service profile & settings
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::put('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::get('/settings', [SettingsController::class, 'index'])->name('settings.index');

    Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/notifications', [DashboardController::class, 'notifications'])->name('notifications');
    Route::get('/expiry', [ExpiryController::class, 'index'])->name('expiry.index')->middleware('permission:expiry-list');
    Route::post('/expiry/{item}/toggle-sale', [ExpiryController::class, 'toggleSale'])->name('expiry.toggle-sale')->middleware('permission:expiry-toggle');

    // UOM Routes
    Route::get('/uoms', [UomController::class, 'index'])->name('uom.index')->middleware('permission:uom-list');
    Route::get('/uoms/create', [UomController::class, 'create'])->name('uom.create')->middleware('permission:uom-create');
    Route::post('/uoms', [UomController::class, 'store'])->name('uom.store')->middleware('permission:uom-create');
    Route::get('/uoms/{uom}/edit', [UomController::class, 'edit'])->name('uom.edit')->middleware('permission:uom-edit');
    Route::put('/uoms/{uom}', [UomController::class, 'update'])->name('uom.update')->middleware('permission:uom-edit');
    Route::delete('/uoms/{uom}', [UomController::class, 'destroy'])->name('uom.destroy')->middleware('permission:uom-delete');

    // Packing Type Routes
    Route::get('/packing-types', [PackingTypeController::class, 'index'])->name('packing-type.index')->middleware('permission:packing-type-list');
    Route::get('/packing-types/create', [PackingTypeController::class, 'create'])->name('packing-type.create')->middleware('permission:packing-type-create');
    Route::post('/packing-types', [PackingTypeController::class, 'store'])->name('packing-type.store')->middleware('permission:packing-type-create');
    Route::get('/packing-types/{packingType}/edit', [PackingTypeController::class, 'edit'])->name('packing-type.edit')->middleware('permission:packing-type-edit');
    Route::put('/packing-types/{packingType}', [PackingTypeController::class, 'update'])->name('packing-type.update')->middleware('permission:packing-type-edit');
    Route::delete('/packing-types/{packingType}', [PackingTypeController::class, 'destroy'])->name('packing-type.destroy')->middleware('permission:packing-type-delete');

    // Product Category Routes
    Route::get('/product-categories', [ProductCategoryController::class, 'index'])->name('product-category.index')->middleware('permission:product-category-list');
    Route::get('/product-categories/create', [ProductCategoryController::class, 'create'])->name('product-category.create')->middleware('permission:product-category-create');
    Route::post('/product-categories', [ProductCategoryController::class, 'store'])->name('product-category.store')->middleware('permission:product-category-create');
    Route::get('/product-categories/{productCategory}/edit', [ProductCategoryController::class, 'edit'])->name('product-category.edit')->middleware('permission:product-category-edit');
    Route::put('/product-categories/{productCategory}', [ProductCategoryController::class, 'update'])->name('product-category.update')->middleware('permission:product-category-edit');
    Route::delete('/product-categories/{productCategory}', [ProductCategoryController::class, 'destroy'])->name('product-category.destroy')->middleware('permission:product-category-delete');

    // Product Group Routes
    Route::get('/product-groups', [ProductGroupController::class, 'index'])->name('product-group.index')->middleware('permission:product-group-list');
    Route::get('/product-groups/create', [ProductGroupController::class, 'create'])->name('product-group.create')->middleware('permission:product-group-create');
    Route::post('/product-groups', [ProductGroupController::class, 'store'])->name('product-group.store')->middleware('permission:product-group-create');
    Route::get('/product-groups/{productGroup}/edit', [ProductGroupController::class, 'edit'])->name('product-group.edit')->middleware('permission:product-group-edit');
    Route::put('/product-groups/{productGroup}', [ProductGroupController::class, 'update'])->name('product-group.update')->middleware('permission:product-group-edit');
    Route::delete('/product-groups/{productGroup}', [ProductGroupController::class, 'destroy'])->name('product-group.destroy')->middleware('permission:product-group-delete');

    // Product Routes & Master Wizard
    Route::get('/products/wizard', [\App\Http\Controllers\ProductWizardController::class, 'index'])->name('product.wizard')->middleware('permission:product-create|product-category-create|product-group-create|uom-create|packing-type-create');
    Route::post('/products/wizard/category', [\App\Http\Controllers\ProductWizardController::class, 'storeCategory'])->name('product.wizard.category')->middleware('permission:product-category-create');
    Route::delete('/products/wizard/category/{category}', [\App\Http\Controllers\ProductWizardController::class, 'deleteCategory'])->name('product.wizard.category.delete')->middleware('permission:product-category-delete');

    Route::post('/products/wizard/group', [\App\Http\Controllers\ProductWizardController::class, 'storeGroup'])->name('product.wizard.group')->middleware('permission:product-group-create');
    Route::delete('/products/wizard/group/{group}', [\App\Http\Controllers\ProductWizardController::class, 'deleteGroup'])->name('product.wizard.group.delete')->middleware('permission:product-group-delete');

    Route::post('/products/wizard/uom', [\App\Http\Controllers\ProductWizardController::class, 'storeUom'])->name('product.wizard.uom')->middleware('permission:uom-create');
    Route::delete('/products/wizard/uom/{uom}', [\App\Http\Controllers\ProductWizardController::class, 'deleteUom'])->name('product.wizard.uom.delete')->middleware('permission:uom-delete');

    Route::post('/products/wizard/packing-type', [\App\Http\Controllers\ProductWizardController::class, 'storePackingType'])->name('product.wizard.packing-type')->middleware('permission:packing-type-create');
    Route::delete('/products/wizard/packing-type/{packingType}', [\App\Http\Controllers\ProductWizardController::class, 'deletePackingType'])->name('product.wizard.packing-type.delete')->middleware('permission:packing-type-delete');

    Route::post('/products/wizard/product', [\App\Http\Controllers\ProductWizardController::class, 'storeProduct'])->name('product.wizard.product')->middleware('permission:product-create');

    Route::get('/products', [ProductController::class, 'index'])->name('product.index')->middleware('permission:product-list');
    Route::get('/products/create', [ProductController::class, 'create'])->name('product.create')->middleware('permission:product-create');
    Route::post('/products', [ProductController::class, 'store'])->name('product.store')->middleware('permission:product-create');
    Route::get('/products/export/csv', [ProductController::class, 'export'])->name('product.export')->middleware('permission:product-list');
    Route::get('/products/import/template', [ProductController::class, 'downloadTemplate'])->name('product.import.template')->middleware('permission:product-create');
    Route::get('/products/import', [ProductController::class, 'importForm'])->name('product.import')->middleware('permission:product-create');
    Route::post('/products/import', [ProductController::class, 'importStore'])->name('product.import.store')->middleware('permission:product-create');
    Route::get('/products/{product}/edit', [ProductController::class, 'edit'])->name('product.edit')->middleware('permission:product-edit');
    Route::put('/products/{product}', [ProductController::class, 'update'])->name('product.update')->middleware('permission:product-edit');
    Route::delete('/products/{product}', [ProductController::class, 'destroy'])->name('product.destroy')->middleware('permission:product-delete');

    // Warehouse Routes
    Route::get('/warehouses', [WarehouseController::class, 'index'])->name('warehouse.index')->middleware('permission:warehouse-list');
    Route::get('/warehouses/create', [WarehouseController::class, 'create'])->name('warehouse.create')->middleware('permission:warehouse-create');
    Route::post('/warehouses', [WarehouseController::class, 'store'])->name('warehouse.store')->middleware('permission:warehouse-create');
    Route::get('/warehouses/{warehouse}/edit', [WarehouseController::class, 'edit'])->name('warehouse.edit')->middleware('permission:warehouse-edit');
    Route::put('/warehouses/{warehouse}', [WarehouseController::class, 'update'])->name('warehouse.update')->middleware('permission:warehouse-edit');
    Route::delete('/warehouses/{warehouse}', [WarehouseController::class, 'destroy'])->name('warehouse.destroy')->middleware('permission:warehouse-delete');

    // Warehouse Details (Drill-down: Warehouses → Rows → Pallets)
    Route::get('/warehouses/details', [WarehouseController::class, 'details'])->name('warehouse.details')->middleware('permission:warehouse-list');
    Route::get('/warehouses/export/pdf', [WarehouseController::class, 'exportPdf'])->name('warehouse.export.pdf')->middleware('permission:warehouse-list');
    Route::get('/warehouses/{warehouse}/rows', [WarehouseController::class, 'getRows'])->name('warehouse.rows')->middleware('permission:warehouse-list|inbound-create|inbound-edit|opening-stock-create|opening-stock-edit|outbound-create|outbound-edit|stock-transfer-list|stock-transfer-create');
    Route::get('/warehouses/rows/{row}/pallets', [WarehouseController::class, 'getPallets'])->name('warehouse.row.pallets')->middleware('permission:warehouse-list|inbound-create|inbound-edit|opening-stock-create|opening-stock-edit|outbound-create|outbound-edit|stock-transfer-list|stock-transfer-create');

    // Vendor Routes
    Route::get('/vendors', [VendorController::class, 'index'])->name('vendor.index')->middleware('permission:vendor-list');
    Route::get('/vendors/create', [VendorController::class, 'create'])->name('vendor.create')->middleware('permission:vendor-create');
    Route::post('/vendors', [VendorController::class, 'store'])->name('vendor.store')->middleware('permission:vendor-create');
    Route::get('/vendors/{vendor}/edit', [VendorController::class, 'edit'])->name('vendor.edit')->middleware('permission:vendor-edit');
    Route::put('/vendors/{vendor}', [VendorController::class, 'update'])->name('vendor.update')->middleware('permission:vendor-edit');
    Route::delete('/vendors/{vendor}', [VendorController::class, 'destroy'])->name('vendor.destroy')->middleware('permission:vendor-delete');

    // Customer Routes
    Route::get('/customers', [CustomerController::class, 'index'])->name('customer.index')->middleware('permission:customer-list');
    Route::get('/customers/create', [CustomerController::class, 'create'])->name('customer.create')->middleware('permission:customer-create');
    Route::post('/customers', [CustomerController::class, 'store'])->name('customer.store')->middleware('permission:customer-create');
    Route::get('/customers/{customer}/edit', [CustomerController::class, 'edit'])->name('customer.edit')->middleware('permission:customer-edit');
    Route::put('/customers/{customer}', [CustomerController::class, 'update'])->name('customer.update')->middleware('permission:customer-edit');
    Route::delete('/customers/{customer}', [CustomerController::class, 'destroy'])->name('customer.destroy')->middleware('permission:customer-delete');


    // Transporter Routes
    Route::get('/transporters', [TransporterController::class, 'index'])->name('transporter.index')->middleware('permission:transporter-list');
    Route::get('/transporters/create', [TransporterController::class, 'create'])->name('transporter.create')->middleware('permission:transporter-create');
    Route::post('/transporters', [TransporterController::class, 'store'])->name('transporter.store')->middleware('permission:transporter-create');
    Route::get('/transporters/{transporter}/edit', [TransporterController::class, 'edit'])->name('transporter.edit')->middleware('permission:transporter-edit');
    Route::put('/transporters/{transporter}', [TransporterController::class, 'update'])->name('transporter.update')->middleware('permission:transporter-edit');
    Route::delete('/transporters/{transporter}', [TransporterController::class, 'destroy'])->name('transporter.destroy')->middleware('permission:transporter-delete');

    // Arrived From Routes
    Route::get('/arrived-from', [ArrivedFromController::class, 'index'])->name('arrived-from.index')->middleware('permission:arrived-from-list');
    Route::get('/arrived-from/create', [ArrivedFromController::class, 'create'])->name('arrived-from.create')->middleware('permission:arrived-from-create');
    Route::post('/arrived-from', [ArrivedFromController::class, 'store'])->name('arrived-from.store')->middleware('permission:arrived-from-create');
    Route::get('/arrived-from/{arrivedFrom}/edit', [ArrivedFromController::class, 'edit'])->name('arrived-from.edit')->middleware('permission:arrived-from-edit');
    Route::put('/arrived-from/{arrivedFrom}', [ArrivedFromController::class, 'update'])->name('arrived-from.update')->middleware('permission:arrived-from-edit');
    Route::delete('/arrived-from/{arrivedFrom}', [ArrivedFromController::class, 'destroy'])->name('arrived-from.destroy')->middleware('permission:arrived-from-delete');

    // Opening Stock Routes
    Route::get('/opening-stock', [OpeningStockController::class, 'index'])->name('opening-stock.index')->middleware('permission:opening-stock-list');
    Route::get('/opening-stock/create', [OpeningStockController::class, 'create'])->name('opening-stock.create')->middleware('permission:opening-stock-create');
    Route::post('/opening-stock', [OpeningStockController::class, 'store'])->name('opening-stock.store')->middleware('permission:opening-stock-create');
    Route::get('/opening-stock/export/csv', [OpeningStockController::class, 'export'])->name('opening-stock.export')->middleware('permission:opening-stock-list');
    Route::get('/opening-stock/import/template', [OpeningStockController::class, 'downloadTemplate'])->name('opening-stock.import.template')->middleware('permission:opening-stock-create');
    Route::get('/opening-stock/import', [OpeningStockController::class, 'importForm'])->name('opening-stock.import')->middleware('permission:opening-stock-create');
    Route::post('/opening-stock/import', [OpeningStockController::class, 'importStore'])->name('opening-stock.import.store')->middleware('permission:opening-stock-create');
    Route::get('/opening-stock/{item}/edit', [OpeningStockController::class, 'edit'])->name('opening-stock.edit')->middleware('permission:opening-stock-edit');
    Route::put('/opening-stock/{item}', [OpeningStockController::class, 'update'])->name('opening-stock.update')->middleware('permission:opening-stock-edit');
    Route::get('/opening-stock/product/{productId}/batches', [OpeningStockController::class, 'productBatches'])->name('opening-stock.product-batches')->middleware('permission:opening-stock-list|opening-stock-create|opening-stock-edit');
    Route::post('/opening-stock/preview-pallets', [OpeningStockController::class, 'previewPallets'])->name('opening-stock.preview-pallets')->middleware('permission:opening-stock-create|opening-stock-edit');
    Route::get('/opening-stock/transaction/{stockIn}', [OpeningStockController::class, 'showTransaction'])->name('opening-stock.transaction.show')->middleware('permission:opening-stock-list');
    Route::get('/opening-stock/transaction/{stockIn}/edit', [OpeningStockController::class, 'editTransaction'])->name('opening-stock.transaction.edit')->middleware('permission:opening-stock-edit');
    Route::put('/opening-stock/transaction/{stockIn}', [OpeningStockController::class, 'updateTransaction'])->name('opening-stock.transaction.update')->middleware('permission:opening-stock-edit');
    Route::delete('/opening-stock/transaction/{stockIn}', [OpeningStockController::class, 'destroyTransaction'])->name('opening-stock.transaction.destroy')->middleware('permission:opening-stock-delete');

    // Inbound Routes
    Route::get('/inbound', [InboundController::class, 'index'])->name('inbound.index')->middleware('permission:inbound-list');
    Route::get('/inbound/create', [InboundController::class, 'create'])->name('inbound.create')->middleware('permission:inbound-create');
    Route::get('/inbound/products-list', [InboundController::class, 'productsList'])->name('inbound.products.list')->middleware('permission:inbound-create|inbound-edit');
    Route::post('/inbound/preview-pallets', [InboundController::class, 'previewPallets'])->name('inbound.preview-pallets')->middleware('permission:inbound-create|inbound-edit');
    Route::post('/inbound', [InboundController::class, 'store'])->name('inbound.store')->middleware('permission:inbound-create');
    Route::get('/inbound/{stockIn}/invoice', [InboundController::class, 'invoice'])->name('inbound.invoice')->middleware('permission:inbound-invoice');
    Route::get('/inbound/{stockIn}/print', [InboundController::class, 'print'])->name('inbound.print')->middleware('permission:inbound-print');
    Route::get('/inbound/{stockIn}/edit', [InboundController::class, 'edit'])->name('inbound.edit')->middleware('permission:inbound-edit');
    Route::put('/inbound/{stockIn}', [InboundController::class, 'update'])->name('inbound.update')->middleware('permission:inbound-edit');
    Route::delete('/inbound/{stockIn}', [InboundController::class, 'destroy'])->name('inbound.destroy')->middleware('permission:inbound-delete');
    Route::get('/inbound/{stockIn}/gate-pass-export', [InboundController::class, 'gatePassExport'])->name('inbound.gate-pass-export')->middleware('permission:inbound-list|inbound-print|inbound-invoice');
    Route::get('/inbound/{stockIn}/items', [InboundController::class, 'getItems'])->name('inbound.items')->middleware('permission:inbound-list');
    Route::post('/stock-items/{item}/split-batch', [InboundController::class, 'splitBatch'])->name('inbound.splitBatch')->middleware('permission:inbound-edit');
    Route::get('/inbound/export/csv', [InboundController::class, 'export'])->name('inbound.export')->middleware('permission:inbound-list');
    Route::post('/inbound/export/selected', [InboundController::class, 'export'])->name('inbound.exportSelected')->middleware('permission:inbound-list');
    Route::get('/inbound/import/template', [InboundController::class, 'downloadTemplate'])->name('inbound.import.template')->middleware('permission:inbound-create');
    Route::get('/inbound/import', [InboundController::class, 'importForm'])->name('inbound.import')->middleware('permission:inbound-create');
    Route::post('/inbound/import', [InboundController::class, 'importStore'])->name('inbound.import.store')->middleware('permission:inbound-create');

    // QC Management Routes
    Route::get('/qc-management', [QcStatusController::class, 'index'])->name('qc.index')->middleware('permission:qc-list');
    Route::post('/qc-status/{item}/update', [QcStatusController::class, 'update'])->name('qc.status.update')->middleware('permission:qc-manage');
    Route::post('/qc-status/bulk-update', [QcStatusController::class, 'bulkUpdate'])->name('qc.bulk.update')->middleware('permission:qc-manage');
    Route::post('/qc-management/auto-reject-expired', [QcStatusController::class, 'autoRejectExpired'])->name('qc.auto.reject')->middleware('permission:qc-manage');

    // Stock Relocation & Pallet Transfers
    Route::get('/stock-transfers', [\App\Http\Controllers\StockTransferController::class, 'index'])->name('stock-transfers.index')->middleware('permission:stock-transfer-list|stock-transfer-create');
    Route::get('/stock-transfers/log', [\App\Http\Controllers\StockTransferController::class, 'log'])->name('stock-transfers.log')->middleware('permission:stock-transfer-list|stock-transfer-create');
    Route::post('/stock-transfers', [\App\Http\Controllers\StockTransferController::class, 'store'])->name('stock-transfers.store')->middleware('permission:stock-transfer-create');
    Route::get('/stock-transfers/product-locations/{product}', [\App\Http\Controllers\StockTransferController::class, 'getProductLocations'])->name('stock-transfers.product-locations')->middleware('permission:stock-transfer-list|stock-transfer-create');
    Route::get('/stock-transfers/available-spaces', [\App\Http\Controllers\StockTransferController::class, 'getAvailableSpaces'])->name('stock-transfers.available-spaces')->middleware('permission:stock-transfer-list|stock-transfer-create');
    Route::post('/stock-transfers/store-multi', [\App\Http\Controllers\StockTransferController::class, 'storeMulti'])->name('stock-transfers.store-multi')->middleware('permission:stock-transfer-create');


    // Outbound Routes
    // ================= OUTBOUND =================
    Route::get('/outbound', [OutboundController::class, 'index'])->name('outbound.index')->middleware('permission:outbound-list');
    Route::get('/outbound/create', [OutboundController::class, 'create'])->name('outbound.create')->middleware('permission:outbound-create');
    Route::post('/outbound', [OutboundController::class, 'store'])->name('outbound.store')->middleware('permission:outbound-create');

    // Static routes BEFORE parameterized {stockOut}
    Route::get('/outbound/export/csv', [OutboundController::class, 'export'])->name('outbound.export')->middleware('permission:outbound-list');
    Route::post('/outbound/export/selected', [OutboundController::class, 'export'])->name('outbound.exportSelected')->middleware('permission:outbound-list');
    Route::get('/outbound/import/template', [OutboundController::class, 'downloadTemplate'])->name('outbound.import.template')->middleware('permission:outbound-create');
    Route::get('/outbound/import', [OutboundController::class, 'importForm'])->name('outbound.import')->middleware('permission:outbound-create');
    Route::post('/outbound/import', [OutboundController::class, 'importStore'])->name('outbound.import.store')->middleware('permission:outbound-create');

    Route::get('/outbound/product-stock/{product}',
        [OutboundController::class, 'productStock']
    )->name('outbound.product.stock')->middleware('permission:outbound-create|outbound-edit|outbound-list');

    Route::post('/outbound/preview-picks', [OutboundController::class, 'previewPicks'])->name('outbound.preview_picks')->middleware('permission:outbound-create|outbound-edit');

    // QUICK VIEW (modal / page)
    Route::get('/outbound/{stockOut}', [OutboundController::class, 'show'])
        ->name('outbound.show')->middleware('permission:outbound-list');

    Route::get('/outbound/{stockOut}/items', [OutboundController::class, 'getItems'])->name('outbound.items')->middleware('permission:outbound-list');

    // FULL INVOICE VIEW + PRINT
    Route::get('/outbound/{stockOut}/invoice', [OutboundController::class, 'invoice'])
        ->name('outbound.invoice')->middleware('permission:outbound-invoice');

    // DISPATCH DETAILS
    Route::get('/outbound/{stockOut}/dispatch-details', [OutboundController::class, 'dispatchDetails'])
        ->name('outbound.dispatch_details')->middleware('permission:outbound-list|outbound-dc|outbound-invoice');

    // DC (Dispatch Challan – short)
    Route::get('/outbound/{stockOut}/dc', [OutboundController::class, 'dc'])
        ->name('outbound.dc')->middleware('permission:outbound-dc');

    Route::get('/outbound/{stockOut}/print', [OutboundController::class, 'print'])->name('outbound.print')->middleware('permission:outbound-print');
    // FUTURE (ready but baad mein use)
    Route::get('/outbound/{stockOut}/edit', [OutboundController::class, 'edit'])->name('outbound.edit')->middleware('permission:outbound-edit');
    Route::put('/outbound/{stockOut}', [OutboundController::class, 'update'])->name('outbound.update')->middleware('permission:outbound-edit');
    Route::delete('/outbound/{stockOut}', [OutboundController::class, 'destroy'])->name('outbound.destroy')->middleware('permission:outbound-delete');

    // Global Stock Group Switch (RM / PM / FG)
    Route::post('/set-active-stock-group', [DashboardController::class, 'setActiveGroup'])->name('active-stock-group.set');

    // Reporting Routes
    Route::prefix('reports')->name('reports.')->group(function () {
        Route::get('/inbound', [ReportController::class, 'inbound'])->name('inbound')->middleware('permission:report-inbound');
        Route::get('/inbound/export', [ReportController::class, 'inboundExport'])->name('inbound.export')->middleware('permission:report-inbound');
        Route::get('/inbound/invoice-suggestions', [ReportController::class, 'inboundInvoiceSuggestions'])->name('inbound.invoice.suggestions')->middleware('permission:report-inbound');

        Route::get('/outbound', [ReportController::class, 'outbound'])->name('outbound')->middleware('permission:report-outbound');
        Route::get('/outbound/export', [ReportController::class, 'outboundExport'])->name('outbound.export')->middleware('permission:report-outbound');
        Route::get('/outbound/invoice-suggestions', [ReportController::class, 'outboundInvoiceSuggestions'])->name('outbound.invoice.suggestions')->middleware('permission:report-outbound');

        Route::get('/warehouse-stock', [ReportController::class, 'warehouseStock'])->name('warehouse-stock')->middleware('permission:report-warehouse-stock');
        Route::get('/warehouse-capacity', [ReportController::class, 'warehouseCapacity'])->name('warehouse-capacity')->middleware('permission:report-warehouse-capacity');

        Route::get('/all-stocks', [ReportController::class, 'allStocks'])->name('all-stocks')->middleware('permission:report-all-stocks');
        Route::get('/all-stocks/export', [ReportController::class, 'allStocksExport'])->name('all-stocks.export')->middleware('permission:report-all-stocks');
        Route::get('/current-stock', [ReportController::class, 'currentStock'])->name('current-stock')->middleware('permission:report-all-stocks');
        Route::get('/current-stock/export', [ReportController::class, 'currentStockExport'])->name('current-stock.export')->middleware('permission:report-all-stocks');
        Route::get('/stock-ledger', [ReportController::class, 'stockLedger'])->name('stock-ledger')->middleware('permission:report-stock-ledger');
        Route::get('/stock-ledger/export', [ReportController::class, 'stockLedgerExport'])->name('stock-ledger.export')->middleware('permission:report-stock-ledger');
        Route::get('/cycle-count', [ReportController::class, 'cycleCount'])->name('cycle-count')->middleware('permission:report-all-stocks|report-warehouse-stock|report-stock-ledger');
        Route::get('/cycle-count/export', [ReportController::class, 'cycleCountExport'])->name('cycle-count.export')->middleware('permission:report-all-stocks|report-warehouse-stock|report-stock-ledger');
        Route::get('/stock-details/{product}', [ReportController::class, 'stockDetails'])->name('stock-details')->middleware('permission:report-all-stocks');
        // PDF endpoints for individual entries
        Route::get('/inbound/{stockIn}/pdf', [ReportController::class, 'inboundPdf'])->name('inbound.pdf')->middleware('permission:report-inbound|report-stock-ledger|inbound-print|inbound-invoice');
        Route::get('/inbound/pdf/{stockIn}', [ReportController::class, 'inboundPdf'])->middleware('permission:report-inbound|report-stock-ledger|inbound-print|inbound-invoice');
        Route::get('/outbound/{stockOut}/pdf', [ReportController::class, 'outboundPdf'])->name('outbound.pdf')->middleware('permission:report-outbound|report-stock-ledger|outbound-print|outbound-invoice|outbound-dc');
        Route::get('/outbound/pdf/{stockOut}', [ReportController::class, 'outboundPdf'])->middleware('permission:report-outbound|report-stock-ledger|outbound-print|outbound-invoice|outbound-dc');
    });

    // Roles & Permissions
    Route::get('roles', [\App\Http\Controllers\RoleController::class, 'index'])->name('roles.index')->middleware('permission:role-list');
    Route::get('roles/create', [\App\Http\Controllers\RoleController::class, 'create'])->name('roles.create')->middleware('permission:role-create');
    Route::post('roles', [\App\Http\Controllers\RoleController::class, 'store'])->name('roles.store')->middleware('permission:role-create');
    Route::get('roles/{role}', [\App\Http\Controllers\RoleController::class, 'show'])->name('roles.show')->middleware('permission:role-list');
    Route::get('roles/{role}/edit', [\App\Http\Controllers\RoleController::class, 'edit'])->name('roles.edit')->middleware('permission:role-edit');
    Route::put('roles/{role}', [\App\Http\Controllers\RoleController::class, 'update'])->name('roles.update')->middleware('permission:role-edit');
    Route::delete('roles/{role}', [\App\Http\Controllers\RoleController::class, 'destroy'])->name('roles.destroy')->middleware('permission:role-delete');

    // Users & Access
    Route::get('users', [\App\Http\Controllers\UserController::class, 'index'])->name('users.index')->middleware('permission:user-list');
    Route::get('users/create', [\App\Http\Controllers\UserController::class, 'create'])->name('users.create')->middleware('permission:user-create');
    Route::post('users', [\App\Http\Controllers\UserController::class, 'store'])->name('users.store')->middleware('permission:user-create');
    Route::get('users/{user}', [\App\Http\Controllers\UserController::class, 'show'])->name('users.show')->middleware('permission:user-list');
    Route::get('users/{user}/edit', [\App\Http\Controllers\UserController::class, 'edit'])->name('users.edit')->middleware('permission:user-edit');
    Route::put('users/{user}', [\App\Http\Controllers\UserController::class, 'update'])->name('users.update')->middleware('permission:user-edit');
    Route::delete('users/{user}', [\App\Http\Controllers\UserController::class, 'destroy'])->name('users.destroy')->middleware('permission:user-delete');
    Route::post('users/{user}/toggle-status', [\App\Http\Controllers\UserController::class, 'toggleStatus'])->name('users.toggle-status')->middleware('permission:user-edit');

    // Shifts Management
    Route::get('shifts', [\App\Http\Controllers\ShiftController::class, 'index'])->name('shifts.index')->middleware('permission:shift-list');
    Route::post('shifts', [\App\Http\Controllers\ShiftController::class, 'store'])->name('shifts.store')->middleware('permission:shift-create');
    Route::put('shifts/{shift}', [\App\Http\Controllers\ShiftController::class, 'update'])->name('shifts.update')->middleware('permission:shift-edit');
    Route::delete('shifts/{shift}', [\App\Http\Controllers\ShiftController::class, 'destroy'])->name('shifts.destroy')->middleware('permission:shift-delete');

    // Login Audit Logs
    Route::get('login-logs', [\App\Http\Controllers\LoginLogController::class, 'index'])->name('login-logs.index')->middleware('permission:login-log-list');

});
