<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\StockIn;
use App\Models\StockInItem;
use App\Models\StockOut;
use App\Models\StockOutItem;
use App\Models\Transporter;
use App\Models\Warehouse;
use App\Models\WarehouseRow;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OutboundController extends Controller
{
    private function generateDispatchedInvoiceNo(): string
    {
        $prefix = 'SPC-OBD-';

        $last = StockOut::whereNotNull('dispatched_invoice_no')
            ->where('dispatched_invoice_no', 'like', $prefix.'%')
            ->orderByDesc('id')
            ->value('dispatched_invoice_no');

        if (! $last) {
            $candidate = $prefix.'000';

            $counter = 0;
            while (StockOut::where('dispatched_invoice_no', $candidate)->exists()) {
                $counter++;
                $candidate = $prefix.str_pad((string) $counter, 3, '0', STR_PAD_LEFT);
            }

            return $candidate;
        }

        $numericPart = substr($last, strlen($prefix));
        $nextNumber = is_numeric($numericPart) ? ((int) $numericPart + 1) : 1;

        $attempts = 0;
        do {
            $candidate = $prefix.str_pad((string) $nextNumber, 3, '0', STR_PAD_LEFT);
            $nextNumber++;
            $attempts++;
        } while (StockOut::where('dispatched_invoice_no', $candidate)->exists() && $attempts < 2000);

        if ($attempts >= 2000) {
            throw new \RuntimeException('Unable to generate unique dispatched invoice number');
        }

        return $candidate;
    }

    private function sortOutboundBatches($batches, ?string $userPo = null, ?string $userIbd = null)
    {
        return $batches->sort(function ($a, $b) use ($userPo, $userIbd) {
            // 0. If user provided PO or IBD, prioritize batches matching PO or IBD
            $aPoMatch = (!empty($userPo) && strtolower(trim($a->po_no ?? '')) === strtolower(trim($userPo))) ? 1 : 0;
            $bPoMatch = (!empty($userPo) && strtolower(trim($b->po_no ?? '')) === strtolower(trim($userPo))) ? 1 : 0;

            $aIbdMatch = (!empty($userIbd) && strtolower(trim($a->ibd_no ?? '')) === strtolower(trim($userIbd))) ? 1 : 0;
            $bIbdMatch = (!empty($userIbd) && strtolower(trim($b->ibd_no ?? '')) === strtolower(trim($userIbd))) ? 1 : 0;

            $aScore = $aPoMatch + $aIbdMatch;
            $bScore = $bPoMatch + $bIbdMatch;

            if ($aScore !== $bScore) {
                return $bScore <=> $aScore; // higher score first
            }

            // 1. FEFO — nearest expiry date first (null expiry treated as far future)
            $aExp = $a->expiry_date
                ? (is_object($a->expiry_date) ? $a->expiry_date->format('Y-m-d') : (string)$a->expiry_date)
                : '9999-12-31';
            $bExp = $b->expiry_date
                ? (is_object($b->expiry_date) ? $b->expiry_date->format('Y-m-d') : (string)$b->expiry_date)
                : '9999-12-31';

            if ($aExp !== $bExp) {
                return strcmp($aExp, $bExp); // earlier expiry first
            }

            // 2. Warehouse order — lower warehouse_id first (Warehouse 1 → Warehouse 2)
            if ($a->warehouse_id != $b->warehouse_id) {
                return $a->warehouse_id <=> $b->warehouse_id;
            }

            // 3. Row order — lower warehouse_row_id first (Row 1 → Row 2 → ...)
            if ($a->warehouse_row_id != $b->warehouse_row_id) {
                return ($a->warehouse_row_id ?: 0) <=> ($b->warehouse_row_id ?: 0);
            }

            // 4. Pallet start — A001 before A002 etc.
            return ($a->pallet_start ?: 0) <=> ($b->pallet_start ?: 0);
        });
    }

    /* ================= LIST ================= */
    public function index(Request $request)
    {
        $query = StockOut::with([
            'warehouse',
            'customer',
            'toWarehouse',
            'transporter',
            'items.product.group',
        ]);

        // Apply source type filter
        if ($request->filled('source_type')) {
            $query->where('source_type', $request->source_type);
        }

        // Apply warehouse filter
        if ($request->filled('warehouse_id')) {
            $query->where('warehouse_id', $request->warehouse_id);
        }

        // Apply customer filter
        if ($request->filled('customer_id')) {
            $query->where('customer_id', $request->customer_id);
        }

        // Apply product filter
        if ($request->filled('product_id')) {
            $productId = $request->product_id;
            $query->whereHas('items', function ($q) use ($productId) {
                $q->where('product_id', $productId);
            });
        }

        // Apply product group filter
        if ($request->filled('product_group_id')) {
            $groupId = $request->product_group_id;
            $query->whereHas('items.product', function ($q) use ($groupId) {
                $q->where('product_group_id', $groupId);
            });
        }

        if ($request->filled('dispatch_no')) {
            $dispatchNos = (array) $request->dispatch_no;
            $query->whereIn('dispatched_invoice_no', $dispatchNos);
        }

        // Apply date filter
        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->date_to);
        }

        // Apply search filter
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('vehicle_no', 'like', "%{$search}%")
                    ->orWhere('vehicle_size', 'like', "%{$search}%")
                    ->orWhere('driver_name', 'like', "%{$search}%")
                    ->orWhere('driver_mobile', 'like', "%{$search}%")
                    ->orWhere('dispatched_invoice_no', 'like', "%{$search}%")
                    ->orWhere('delivery_no', 'like', "%{$search}%")
                    ->orWhere('gatepass_no', 'like', "%{$search}%")
                    ->orWhere('remarks', 'like', "%{$search}%")
                    ->orWhereHas('customer', fn($tq) => $tq->where('name', 'like', "%{$search}%"))
                    ->orWhereHas('transporter', fn($tq) => $tq->where('name', 'like', "%{$search}%"))
                    ->orWhereHas('toWarehouse', fn($wq) => $wq->where('name', 'like', "%{$search}%"))
                    ->orWhereHas('items', function($iq) use ($search) {
                        $iq->where('sap_batch', 'like', "%{$search}%")
                           ->orWhere('vendor_batch', 'like', "%{$search}%")
                           ->orWhereHas('product', fn($pq) => $pq->where('item_code', 'like', "%{$search}%")->orWhere('name', 'like', "%{$search}%"));
                    });
            });
        }

        $transactions = $query->latest()->paginate(25);

        $warehouses = Warehouse::orderBy('name')->get();
        $customers = Customer::where('status', 1)->orderBy('name')->get();
        $productGroups = ProductGroup::where('status', 1)->orderBy('name')->get();

        $dispatchNos = StockOut::whereNotNull('dispatched_invoice_no')
            ->where('dispatched_invoice_no', '!=', '')
            ->distinct()
            ->orderBy('dispatched_invoice_no', 'asc')
            ->pluck('dispatched_invoice_no');

        return view('outbound.index', compact('transactions', 'warehouses', 'customers', 'productGroups', 'dispatchNos'));
    }

    /* ================= CREATE ================= */
    public function create()
    {
        return view('outbound.create', [
            'warehouses'   => Warehouse::orderBy('name')->get(),
            'customers'    => Customer::orderBy('name')->get(),
            'products'     => Product::orderBy('name')->get(),
            'transporters' => Transporter::orderBy('name')->get(),
            'nextDispatchedInvoiceNo' => $this->generateDispatchedInvoiceNo(),
        ]);
    }

    /* ================= PRODUCT STOCK (AJAX) ================= */
    public function productStock(Request $request, $productId)
    {
        $warehouseId = $request->query('warehouse_id');
        $product = Product::find($productId);
        $palletsPerPacking = $product ? ($product->cartons_per_pallet ?? null) : null;

        $query = StockInItem::with(['warehouse', 'warehouseRow'])
            ->where('product_id', $productId)
            ->where('balance_quantity', '>', 0.001);

        if ($warehouseId && $warehouseId !== 'auto') {
            $query->where('warehouse_id', $warehouseId);
        }

        // For customer sales, exclude expired, near-expiry, blocked, and rejected stock
        $outboundType = $request->query('outbound_type');
        if ($outboundType === 'customer') {
            $query->where(function ($q) {
                $q->where('block_stock', false)
                  ->where('quality_clearance', '!=', 'rejected')
                  ->where(function ($q2) {
                      $q2->whereNull('expiry_date')
                         ->orWhere('expiry_date', '>=', now()->toDateString());
                  })
                  ->orWhere('allow_expired_sale', true);
            });
        }

        $items = $query->orderBy('warehouse_id')
            ->orderBy('created_at', 'asc')
            ->orderBy('warehouse_row_id', 'asc')
            ->orderBy('pallet_start', 'asc')
            ->get();

        $data = $items->groupBy('warehouse_id')
            ->map(function ($group) use ($palletsPerPacking) {
                $firstItem = $group->first();
                $packSize = $firstItem ? (float) $firstItem->pack_size_snapshot : 1;
                if ($packSize <= 0) $packSize = 1;
                
                $totalPieces = $group->sum('balance_quantity');
                $totalCartons = floor($totalPieces / $packSize);

                return [
                    'warehouse_id'       => $firstItem->warehouse_id,
                    'warehouse'          => $firstItem->warehouse->name,
                    'total_stock'        => $totalCartons,
                    'cartons_per_pallet' => $palletsPerPacking,
                    'batches'            => $group->map(function ($b) {
                        return [
                            'id'        => $b->id,
                            'row_id'    => $b->warehouse_row_id,
                            'row_name'  => optional($b->warehouseRow)->row_name ?? optional($b->warehouseRow)->name ?? 'Row ' . $b->warehouse_row_id,
                            'batch'     => $b->sap_batch ?? $b->vendor_batch ?? 'NO-BATCH',
                            'available' => $b->balance_quantity,
                            'pack'      => $b->pack_size_snapshot,
                            'po_no'     => $b->po_no,
                            'ibd_no'    => $b->ibd_no,
                            'mfg'       => $b->mfg_date,
                            'expiry'    => $b->expiry_date,
                        ];
                    })->values(),
                ];
            })->values();

        return response()->json($data);
    }

    /* ================= STORE ================= */
    public function store(Request $request)
    {
        if ($request->has('items') && is_array($request->items)) {
            $filteredItems = collect($request->items)
                ->filter(function ($item) {
                    return !empty($item['product_id']);
                })
                ->values()
                ->toArray();
            $request->merge(['items' => $filteredItems]);
        }

        $request->validate([
            'outbound_type'               => 'required|in:warehouse,customer',
            'customer_id'                 => 'required_if:outbound_type,customer',
            'to_warehouse_id'             => 'required_if:outbound_type,warehouse',
            'shipment_type'               => 'nullable|string',
            'dispatched_invoice_no'        => 'nullable|string|max:80',
            'entry_date'                  => 'nullable|date',
            'items'                       => 'required|array|min:1',
            'items.*.product_id'          => 'required|exists:products,id',
            'items.*.warehouse_id'        => 'nullable',
            'items.*.units_dispatch'      => 'required|integer|min:1',
        ]);

        try {
            DB::transaction(function () use ($request) {

                if ($request->filled('dispatched_invoice_no')
                    && StockOut::where('dispatched_invoice_no', $request->dispatched_invoice_no)->exists()) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'dispatched_invoice_no' => 'Dispatched invoice no already exists.',
                    ]);
                }

                /* ========= SAFE FIRST ITEM ========= */
                $firstItem = collect($request->items)->first();

                if (! $firstItem || empty($firstItem['product_id'])) {
                    throw new \Exception('Invalid items data');
                }

                if ($request->outbound_type === 'warehouse') {
                    $destinationWarehouse = Warehouse::findOrFail($request->to_warehouse_id);
                    $totalPalletsNeeded = 0;
                    foreach ($request->items as $it) {
                        $totalPalletsNeeded += (int) ($it['pallets_returned'] ?? 0);
                    }

                    if ($totalPalletsNeeded > 0) {
                        $freePallets = \App\Services\WarehouseRowFifo::getFreeRowCapacity($destinationWarehouse->id);
                        if ($freePallets < $totalPalletsNeeded) {
                            throw new \Exception("Warehouse is full. Cannot transfer more stock to {$destinationWarehouse->name}. Only {$freePallets} pallet slots available, but {$totalPalletsNeeded} needed.");
                        }
                    }
                }

                /* ========= AUTO DISPATCH INVOICE (UNIQUE) ========= */
                $invoiceNo = $request->dispatched_invoice_no ?: $this->generateDispatchedInvoiceNo();

                /* ========= OUTBOUND HEADER ========= */
                $headerWarehouseId = $firstItem['warehouse_id'] && $firstItem['warehouse_id'] !== 'auto' 
                    ? $firstItem['warehouse_id'] 
                    : Warehouse::where('status', 1)->value('id');

                $stockOut = StockOut::create([
                    'user_id'              => auth()->id(),
                    'source_type'          => $request->outbound_type === 'customer' ? 'sale' : 'transfer',
                    'warehouse_id'         => $headerWarehouseId, // Representative WH
                    'to_warehouse_id'      => $request->to_warehouse_id,
                    'customer_id'          => $request->customer_id,
                    'transporter_id'       => $request->transporter_id,
                    'shipment_type'        => $request->shipment_type,
                    'dispatched_invoice_no'=> $invoiceNo,
                    'dispatcher_sig'       => $request->dispatcher_sig,
                    'picker'               => $request->picker,
                    'da_no'                => $request->da_no,
                    'seal_no'              => $request->seal_no,
                    'gatepass_no'          => $request->gatepass_no,
                    'vehicle_no'           => $request->vehicle_no,
                    'vehicle_size'         => $request->vehicle_size,
                    'driver_name'          => $request->driver_name,
                    'driver_mobile'        => $request->driver_mobile,
                    'vehicle_in_time'      => $request->vehicle_in_time,
                    'vehicle_out_time'     => $request->vehicle_out_time,
                    'remarks'              => $request->remarks,
                ]);

                $inbound = null;

                foreach ($request->items as $it) {
                    $productId = $it['product_id'];
                    $itWarehouseId = $it['warehouse_id'];
                    $unitsRemaining = (float) $it['units_dispatch'];
                    
                    // User provided hints
                    $userPo = isset($it['po_no']) && $it['po_no'] !== '-' && trim($it['po_no']) !== '' ? trim($it['po_no']) : null;
                    $userIbd = isset($it['ibd_no']) && $it['ibd_no'] !== '-' && trim($it['ibd_no']) !== '' ? trim($it['ibd_no']) : null;
                    $stoNo = $it['sto_no'] ?? null;

                    // Find batches for this product
                    $batchQuery = StockInItem::where('product_id', $productId)
                        ->where('balance_quantity', '>', 0);

                    if ($itWarehouseId && $itWarehouseId !== 'auto') {
                        $batchQuery->where('warehouse_id', $itWarehouseId);
                    }

                    // For customer sales, exclude blocked, rejected, expired, and near-expiry stock
                    // unless allow_expired_sale is set on the batch
                    if ($request->outbound_type === 'customer') {
                        $batchQuery->where(function ($q) {
                            $q->where('block_stock', false)
                              ->where('quality_clearance', '!=', 'rejected')
                              ->where(function ($q2) {
                                  $q2->whereNull('expiry_date')
                                     ->orWhere('expiry_date', '>=', now()->toDateString());
                              })
                              ->orWhere('allow_expired_sale', true);
                        });
                    }

                    $batches = $batchQuery->lockForUpdate()->get();
                    $batches = $this->sortOutboundBatches($batches, $userPo, $userIbd);

                    // If manual override is selected (warehouse_row_id hint)
                    $manualRowId = !empty($it['warehouse_row_id']) ? (int) $it['warehouse_row_id'] : null;
                    if ($manualRowId) {
                        $batches = $batches->sortBy(function($b) use ($manualRowId) {
                            return $b->warehouse_row_id == $manualRowId ? 0 : 1;
                        });
                    }

                    if ($batches->isEmpty()) {
                        $productName = Product::find($productId)->name ?? $productId;

                        // Check if any stock exists before filtering
                        $anyStockExists = StockInItem::where('product_id', $productId)
                            ->where('warehouse_id', $itWarehouseId)
                            ->where('balance_quantity', '>', 0)
                            ->exists();

                        if ($anyStockExists && $request->outbound_type === 'customer') {
                            throw new \Exception("Cannot dispatch product '{$productName}'. Available stock is expired, near-expiry, blocked, or rejected.");
                        }

                        throw new \Exception("No valid stock available for product '{$productName}' in selected warehouse.");
                    }

                    $totalUnitsForThisItem = (float) $it['units_dispatch'];
                    $totalPalletsForThisItem = (int) ($it['pallets_returned'] ?? 0);
                    $palletsDistributed = 0;

                    foreach ($batches as $batch) {
                        if ($unitsRemaining <= 0) break;

                        $pack = (float) $batch->pack_size_snapshot;
                        if ($pack <= 0) continue;

                        $batchAvailableUnits = floor($batch->balance_quantity / $pack);
                        if ($batchAvailableUnits <= 0) continue;

                        $unitsToTake = min($unitsRemaining, $batchAvailableUnits);
                        $qtyToTake = $unitsToTake * $pack;

                        // Deduct from source batch using Eloquent (ensures transaction participation)
                        $batch->decrement('balance_quantity', $qtyToTake);

                        // Calculate FIFO pallet deductions
                        $maxPerPallet = $batch->product?->cartons_per_pallet ?? null;
                        
                        $palletDeductions = [];
                        
                        if ($maxPerPallet && $maxPerPallet > 0 && $batch->pallets_used > 0) {
                            $maxPerPalletInUnits = $maxPerPallet * $pack;
                            
                            // Reconstruct PRE-deduction pallet state
                            $preDecrementBalance = $batch->balance_quantity + $qtyToTake;
                            
                            // Temporarily set balance_quantity to pre-decrement to get correct pallets
                            $originalBalance = $batch->balance_quantity;
                            $batch->balance_quantity = $preDecrementBalance;
                            $currentPallets = $batch->getPalletBalances();
                            $batch->balance_quantity = $originalBalance;
                            
                            // getPalletBalances() skips emptied pallets (qty=0). 
                            // The keys are sequential integers (0, 1, 2, ...) corresponding to active pallets.
                            $preActivePallets = count($currentPallets);
                            
                            // Now deduct from the LEFTMOST (earliest) pallets first
                            $remTake = $qtyToTake;
                            foreach ($currentPallets as $pIdx => $pQty) {
                                if ($remTake <= 0) break;
                                if ($pQty <= 0) continue;
                                
                                $takeHere = min($remTake, $pQty);
                                $remTake -= $takeHere;
                                $currentPallets[$pIdx] -= $takeHere;
                                
                                $palletDeductions[] = [
                                    'position' => $batch->pallet_start !== null ? ($batch->pallet_start + $pIdx) : null,
                                    'qty' => $takeHere,
                                    'units' => $takeHere / $pack
                                ];
                            }
                        } else {
                            $palletDeductions[] = [
                                'position' => null,
                                'qty' => $qtyToTake,
                                'units' => $unitsToTake
                            ];
                        }

                        foreach ($palletDeductions as $pIdx => $deduction) {
                            StockOutItem::create([
                                'stock_out_id'        => $stockOut->id,
                                'stock_in_item_id'    => $batch->id,
                                'product_id'          => $batch->product_id,
                                'warehouse_id'        => $batch->warehouse_id,
                                'warehouse_row_id'    => $batch->warehouse_row_id,
                                'sap_batch'           => $batch->sap_batch,
                                'vendor_batch'        => $batch->vendor_batch,
                                'units_dispatch'      => $deduction['units'],
                                'pack_size_snapshot'  => $pack,
                                'dispatch_quantity'   => $deduction['qty'],
                                'po_no'               => $userPo ?: $batch->po_no,
                                'ibd_no'              => $userIbd ?: $batch->ibd_no,
                                'sto_no'              => $stoNo,
                                'mfg_date'            => $batch->mfg_date,
                                'expiry_date'         => $batch->expiry_date,
                                'pallets_returned'    => 1,
                                'pallet_position'     => $deduction['position'],
                            ]);
                        }

                        /* ===== TRANSFER → CREATE INBOUND ITEM ===== */
                        if ($request->outbound_type === 'warehouse') {
                            if (! $inbound) {
                                $inbound = StockIn::create([
                                    'source_type'   => 'transfer',
                                    'warehouse_id'  => $request->to_warehouse_id,
                                    'shipment_type' => 'manual',
                                    'remarks'       => 'Transfer from warehouse '.$batch->warehouse_id,
                                ]);
                            }

                            // Use WarehouseRowFifo to assign proper rows in destination warehouse
                            $cpp = $batch->product ? (int) $batch->product->cartons_per_pallet : 0;
                            $splits = \App\Services\WarehouseRowFifo::assign(
                                (int) $request->to_warehouse_id,
                                $palletsToTake,
                                $unitsToTake,
                                $pack,
                                true,
                                $cpp
                            );

                            foreach ($splits as $split) {
                                StockInItem::create([
                                    'stock_in_id'        => $inbound->id,
                                    'product_id'         => $batch->product_id,
                                    'warehouse_id'       => $request->to_warehouse_id,
                                    'warehouse_row_id'   => $split['warehouse_row_id'],
                                    'sap_batch'          => $batch->sap_batch,
                                    'vendor_batch'       => $batch->vendor_batch,
                                    'mfg_date'           => $batch->mfg_date,
                                    'expiry_date'        => $batch->expiry_date,
                                    'units_received'     => $split['units'],
                                    'pack_size_snapshot' => $pack,
                                    'total_quantity'     => $split['qty'],
                                    'balance_quantity'   => $split['qty'],
                                    'pallets_used'       => $split['pallets'] > 0 ? $split['pallets'] : null,
                                    'use_pallets'        => $split['pallets'] > 0,
                                    'pallet_start'       => $split['pallet_start'] ?? null,
                                    'last_pallet_vacant' => 0,
                                    'quality_clearance'  => $batch->quality_clearance ?? 'approved',
                                    'sound_stock'        => $batch->sound_stock ?? true,
                                    'block_stock'        => $batch->block_stock ?? false,
                                    'hold_stock'         => $batch->hold_stock ?? false,
                                    'po_no'              => $userPo ?: $batch->po_no,
                                    'ibd_no'             => $userIbd ?: $batch->ibd_no,
                                ]);
                            }
                        }

                        $unitsRemaining -= $unitsToTake;
                    }

                    if ($unitsRemaining > 0) {
                        $productName = Product::find($productId)->name ?? $productId;
                        throw new \Exception("Insufficient stock for product '$productName'. Needed $unitsRemaining more units.");
                    }
                }

                // Apply backdated entry date if user has permission
                if ($request->filled('entry_date') && auth()->user()->can('outbound-backdate')) {
                    $entryTimestamp = \Carbon\Carbon::parse($request->entry_date)->setTimeFrom(now());
                    DB::table('stock_outs')->where('id', $stockOut->id)->update([
                        'created_at' => $entryTimestamp,
                        'updated_at' => $entryTimestamp,
                    ]);
                    DB::table('stock_out_items')->where('stock_out_id', $stockOut->id)->update([
                        'created_at' => $entryTimestamp,
                        'updated_at' => $entryTimestamp,
                    ]);
                    if (!empty($inbound)) {
                        DB::table('stock_ins')->where('id', $inbound->id)->update([
                            'created_at' => $entryTimestamp,
                            'updated_at' => $entryTimestamp,
                        ]);
                        DB::table('stock_in_items')->where('stock_in_id', $inbound->id)->update([
                            'created_at' => $entryTimestamp,
                            'updated_at' => $entryTimestamp,
                        ]);
                    }
                }
            });

            \Illuminate\Support\Facades\Log::info("Transaction COMMITTED successfully");

            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'success' => true,
                    'message' => 'Outbound & Dispatch completed successfully',
                    'redirect' => route('outbound.index')
                ]);
            }

            return redirect()
                ->route('outbound.index')
                ->with('success', 'Outbound & Dispatch completed successfully');

        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error('Outbound Transaction Failed: ' . $e->getMessage());
            
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json(['message' => $e->getMessage()], 422);
            }
            
            return back()
                ->withInput()
                ->withErrors(['error' => 'System Error: ' . $e->getMessage()]);
        }
    }

    /* ================= EDIT ================= */
    public function edit(StockOut $stockOut)
    {
        $stockOut->load([
            'warehouse',
            'toWarehouse',
            'customer',
            'transporter',
            'items.product',
            'items.product.uom',
        ]);

        $groupedItems = $stockOut->items->groupBy(function($item) {
            return $item->product_id . '_' . $item->warehouse_id . '_' . $item->po_no . '_' . $item->ibd_no . '_' . $item->sto_no;
        })->map(function($group) {
            $first = $group->first();
            return [
                'product_id' => $first->product_id,
                'product_name' => optional($first->product)->name,
                'item_code' => optional($first->product)->item_code,
                'warehouse_id' => $first->warehouse_id,
                'warehouse_name' => optional($first->warehouse)->name,
                'units_dispatch' => $group->sum('units_dispatch'),
                'pack_size' => $first->pack_size_snapshot,
                'total_qty' => $group->sum('dispatch_quantity'),
                'po_no' => $first->po_no,
                'ibd_no' => $first->ibd_no,
                'sto_no' => $first->sto_no,
                'pallets_returned' => $group->sum('pallets_returned'),
            ];
        })->values();

        $warehouses = Warehouse::where('status', 1)->orderBy('name')->get();
        $customers = Customer::where('status', 1)->orderBy('name')->get();
        $transporters = Transporter::where('status', 1)->orderBy('name')->get();

        $dispatchNos = StockOut::whereNotNull('dispatched_invoice_no')
            ->where('dispatched_invoice_no', '!=', '')
            ->distinct()
            ->orderBy('dispatched_invoice_no', 'asc')
            ->pluck('dispatched_invoice_no');

        return view('outbound.edit', [
            'stockOut' => $stockOut,
            'groupedItems' => $groupedItems,
            'warehouses' => $warehouses,
            'customers' => $customers,
            'transporters' => $transporters,
            'products' => Product::where('status', 1)->orderBy('name')->get(),
            'dispatchNos' => $dispatchNos,
        ]);
    }

    /* ================= UPDATE ================= */
    public function update(Request $request, StockOut $stockOut)
    {
        if ($request->has('items') && is_array($request->items)) {
            $filteredItems = collect($request->items)
                ->filter(function ($item) {
                    return !empty($item['product_id']);
                })
                ->values()
                ->toArray();
            $request->merge(['items' => $filteredItems]);
        }

        $request->validate([
            'outbound_type'               => 'required|in:warehouse,customer',
            'customer_id'                 => 'required_if:outbound_type,customer',
            'to_warehouse_id'             => 'required_if:outbound_type,warehouse',
            'shipment_type'               => 'nullable|string',
            'dispatched_invoice_no'        => 'nullable|string|max:80',
            'entry_date'                  => 'nullable|date',
            'items'                       => 'required|array|min:1',
            'items.*.product_id'          => 'required|exists:products,id',
            'items.*.warehouse_id'        => 'nullable',
            'items.*.units_dispatch'      => 'required|integer|min:1',
        ]);

        try {
            DB::transaction(function () use ($request, $stockOut) {

                if ($request->filled('dispatched_invoice_no')
                    && StockOut::where('dispatched_invoice_no', $request->dispatched_invoice_no)->where('id', '!=', $stockOut->id)->exists()) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'dispatched_invoice_no' => 'Dispatched invoice no already exists.',
                    ]);
                }

                if ($stockOut->source_type === 'transfer') {
                    throw new \Exception("Warehouse transfers cannot be edited because their destination stock might have already been used. Please delete the transfer and create a new one.");
                }

                $firstItem = collect($request->items)->first();

                // 1. Revert Existing Items (balance only — never modify inbound pallets_used)
                foreach ($stockOut->items as $item) {
                    $sourceBatch = StockInItem::lockForUpdate()->find($item->stock_in_item_id);
                    if ($sourceBatch) {
                        $sourceBatch->increment('balance_quantity', $item->dispatch_quantity);
                    }
                }
                
                // Delete old items
                $stockOut->items()->delete();

                // 2. Update Header
                $headerWarehouseId = $firstItem['warehouse_id'] && $firstItem['warehouse_id'] !== 'auto' 
                    ? $firstItem['warehouse_id'] 
                    : Warehouse::where('status', 1)->value('id');

                $stockOut->update([
                    'warehouse_id'         => $headerWarehouseId,
                    'customer_id'          => $request->customer_id,
                    'transporter_id'       => $request->transporter_id,
                    'shipment_type'        => $request->shipment_type,
                    'dispatched_invoice_no'=> $request->dispatched_invoice_no,
                    'dispatcher_sig'       => $request->dispatcher_sig,
                    'picker'               => $request->picker,
                    'da_no'                => $request->da_no,
                    'seal_no'              => $request->seal_no,
                    'gatepass_no'          => $request->gatepass_no,
                    'vehicle_no'           => $request->vehicle_no,
                    'vehicle_size'         => $request->vehicle_size,
                    'driver_name'          => $request->driver_name,
                    'driver_mobile'        => $request->driver_mobile,
                    'vehicle_in_time'      => $request->vehicle_in_time,
                    'vehicle_out_time'     => $request->vehicle_out_time,
                    'remarks'              => $request->remarks,
                ]);

                // 3. Process New Items (FIFO)
                foreach ($request->items as $it) {
                    $productId = $it['product_id'];
                    $itWarehouseId = $it['warehouse_id'];
                    $unitsRemaining = (float) $it['units_dispatch'];
                    
                    $userPo = isset($it['po_no']) && $it['po_no'] !== '-' && trim($it['po_no']) !== '' ? trim($it['po_no']) : null;
                    $userIbd = isset($it['ibd_no']) && $it['ibd_no'] !== '-' && trim($it['ibd_no']) !== '' ? trim($it['ibd_no']) : null;
                    $stoNo = $it['sto_no'] ?? null;

                    $batchQuery = StockInItem::where('product_id', $productId)
                        ->where('balance_quantity', '>', 0);

                    if ($itWarehouseId && $itWarehouseId !== 'auto') {
                        $batchQuery->where('warehouse_id', $itWarehouseId);
                    }

                    if ($request->outbound_type === 'customer') {
                        $batchQuery->where(function ($q) {
                            $q->where('block_stock', false)
                              ->where('quality_clearance', '!=', 'rejected')
                              ->where(function ($q2) {
                                  $q2->whereNull('expiry_date')
                                     ->orWhere('expiry_date', '>=', now()->toDateString());
                              })
                              ->orWhere('allow_expired_sale', true);
                        });
                    }

                    $batches = $batchQuery->lockForUpdate()->get();
                    $batches = $this->sortOutboundBatches($batches, $userPo, $userIbd);

                    // If manual override is selected (warehouse_row_id hint)
                    $manualRowId = !empty($it['warehouse_row_id']) ? (int) $it['warehouse_row_id'] : null;
                    if ($manualRowId) {
                        $batches = $batches->sortBy(function($b) use ($manualRowId) {
                            return $b->warehouse_row_id == $manualRowId ? 0 : 1;
                        });
                    }

                    if ($batches->isEmpty()) {
                        $productName = Product::find($productId)->name ?? $productId;
                        
                        $anyStockExists = StockInItem::where('product_id', $productId)
                            ->where('warehouse_id', $itWarehouseId)
                            ->where('balance_quantity', '>', 0)
                            ->exists();

                        if ($anyStockExists && $request->outbound_type === 'customer') {
                            throw new \Exception("Cannot dispatch product '{$productName}'. Available stock is expired, near-expiry, blocked, or rejected.");
                        }
                        
                        throw new \Exception("No valid stock available for product '{$productName}' in selected warehouse.");
                    }

                    $totalUnitsForThisItem = (float) $it['units_dispatch'];
                    $totalPalletsForThisItem = (int) ($it['pallets_returned'] ?? 0);
                    $palletsDistributed = 0;

                    foreach ($batches as $batch) {
                        if ($unitsRemaining <= 0) break;

                        $pack = (float) $batch->pack_size_snapshot;
                        if ($pack <= 0) continue;

                        $batchAvailableUnits = floor($batch->balance_quantity / $pack);
                        if ($batchAvailableUnits <= 0) continue;

                        $unitsToTake = min($unitsRemaining, $batchAvailableUnits);
                        $qtyToTake = $unitsToTake * $pack;

                        $batch->decrement('balance_quantity', $qtyToTake);

                        // Calculate FIFO pallet deductions
                        $maxPerPallet = $batch->product?->cartons_per_pallet ?? null;
                        
                        $palletDeductions = [];
                        
                        if ($maxPerPallet && $maxPerPallet > 0 && $batch->pallets_used > 0) {
                            $maxPerPalletInUnits = $maxPerPallet * $pack;
                            
                            $preDecrementBalance = $batch->balance_quantity + $qtyToTake;
                            
                            $originalBalance = $batch->balance_quantity;
                            $batch->balance_quantity = $preDecrementBalance;
                            $currentPallets = $batch->getPalletBalances();
                            $batch->balance_quantity = $originalBalance;
                            
                            $preActivePallets = count($currentPallets);
                            
                            $remTake = $qtyToTake;
                            foreach ($currentPallets as $pIdx => $pQty) {
                                if ($remTake <= 0) break;
                                if ($pQty <= 0) continue;
                                
                                $takeHere = min($remTake, $pQty);
                                $remTake -= $takeHere;
                                $currentPallets[$pIdx] -= $takeHere;
                                
                                $palletDeductions[] = [
                                    'position' => $batch->pallet_start !== null ? ($batch->pallet_start + $pIdx) : null,
                                    'qty' => $takeHere,
                                    'units' => $takeHere / $pack
                                ];
                            }
                        } else {
                            $palletDeductions[] = [
                                'position' => null,
                                'qty' => $qtyToTake,
                                'units' => $unitsToTake
                            ];
                        }

                        foreach ($palletDeductions as $pIdx => $deduction) {
                            StockOutItem::create([
                                'stock_out_id'        => $stockOut->id,
                                'stock_in_item_id'    => $batch->id,
                                'product_id'          => $batch->product_id,
                                'warehouse_id'        => $batch->warehouse_id,
                                'warehouse_row_id'    => $batch->warehouse_row_id,
                                'sap_batch'           => $batch->sap_batch,
                                'vendor_batch'        => $batch->vendor_batch,
                                'units_dispatch'      => $deduction['units'],
                                'pack_size_snapshot'  => $pack,
                                'dispatch_quantity'   => $deduction['qty'],
                                'po_no'               => $userPo ?: $batch->po_no,
                                'ibd_no'              => $userIbd ?: $batch->ibd_no,
                                'sto_no'              => $stoNo,
                                'mfg_date'            => $batch->mfg_date,
                                'expiry_date'         => $batch->expiry_date,
                                'pallets_returned'    => 1,
                                'pallet_position'     => $deduction['position'],
                            ]);
                        }

                        $unitsRemaining -= $unitsToTake;
                    }

                    if ($unitsRemaining > 0) {
                        $productName = Product::find($productId)->name ?? $productId;
                        throw new \Exception("Insufficient stock for product '$productName'. Needed $unitsRemaining more units.");
                    }
                }

                // Apply backdated entry date if user has permission
                if ($request->filled('entry_date') && auth()->user()->can('outbound-backdate')) {
                    $entryTimestamp = \Carbon\Carbon::parse($request->entry_date)->setTimeFrom(now());
                    DB::table('stock_outs')->where('id', $stockOut->id)->update([
                        'created_at' => $entryTimestamp,
                        'updated_at' => $entryTimestamp,
                    ]);
                    DB::table('stock_out_items')->where('stock_out_id', $stockOut->id)->update([
                        'created_at' => $entryTimestamp,
                        'updated_at' => $entryTimestamp,
                    ]);
                    if (!empty($inbound)) {
                        DB::table('stock_ins')->where('id', $inbound->id)->update([
                            'created_at' => $entryTimestamp,
                            'updated_at' => $entryTimestamp,
                        ]);
                        DB::table('stock_in_items')->where('stock_in_id', $inbound->id)->update([
                            'created_at' => $entryTimestamp,
                            'updated_at' => $entryTimestamp,
                        ]);
                    }
                }
            });

            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'success' => true,
                    'message' => 'Outbound updated successfully',
                    'redirect' => route('outbound.index')
                ]);
            }

            return redirect()
                ->route('outbound.index')
                ->with('success', 'Outbound updated successfully');

        } catch (\Exception $e) {
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json(['message' => $e->getMessage()], 422);
            }
            return back()->withInput()->withErrors(['error' => $e->getMessage()]);
        }
    }

    public function destroy(StockOut $stockOut)
    {
        try {
            DB::transaction(function () use ($stockOut) {
                // Revert stock balance to original stock_in_items location
                foreach ($stockOut->items as $item) {
                    $sourceBatch = StockInItem::lockForUpdate()->find($item->stock_in_item_id);
                    if ($sourceBatch) {
                        $sourceBatch->increment('balance_quantity', $item->dispatch_quantity);
                    }
                }
                $stockOut->items()->delete();
                $stockOut->delete();
            });

            return redirect()
                ->route('outbound.index')
                ->with('success', 'Outbound dispatch deleted and stock restored to original pallet location.');
        } catch (\Exception $e) {
            return back()->with('error', 'Error deleting dispatch: ' . $e->getMessage());
        }
    }
    public function print(StockOut $stockOut)
    {
        $stockOut->load([
            'items.product',
            'items.product.uom',
            'warehouse',
            'customer',
            'toWarehouse',
            'transporter',
            'items.warehouseRow',
        ]);

        return view('outbound.print', compact('stockOut'));
    }

    public function show(StockOut $stockOut)
    {
        $stockOut->load([
            'warehouse',
            'toWarehouse',
            'customer',
            'transporter',
            'items.product',
            'items.product.uom',
            'items.sourceStockInItem',
            'items.warehouseRow',
        ]);

        return view('outbound.quick_view', compact('stockOut'));
    }

    public function invoice(StockOut $stockOut)
    {
        $stockOut->load([
            'warehouse',
            'toWarehouse',
            'customer',
            'transporter',
            'items.product',
            'items.sourceStockInItem',
            'items.sourceStockInItem.warehouse',
            'items.product.uom',
            'items.warehouseRow',
        ]);
//        print_r($stockOut->toArray());
        return view('outbound.invoice', compact('stockOut'));
    }

    public function dispatchDetails(StockOut $stockOut)
    {
        $stockOut->load([
            'warehouse',
            'toWarehouse',
            'customer',
            'transporter',
            'items.product',
            'items.sourceStockInItem',
            'items.product.uom',
            'items.product.packingType',
            'items.warehouseRow',
        ]);

        return view('outbound.dispatch_details', compact('stockOut'));
    }

    public function dc(StockOut $stockOut)
    {
        $stockOut->load([
            'warehouse',
            'toWarehouse',
            'customer',
            'transporter',
            'items.product',
            'items.sourceStockInItem',
            'items.product.uom',
            'items.warehouseRow',
        ]);

        return view('outbound.dc', compact('stockOut'));
    }

    public function export(Request $request)
    {
        // Build row-letter mapping and digits padding
        $rowLetterMap = WarehouseRow::getRowLetterMap();
        $rowDigitsMap = WarehouseRow::getRowDigitsMap();

        $query = StockOutItem::with([
            'stockOut.warehouse', 'stockOut.customer', 'stockOut.toWarehouse', 'stockOut.transporter',
            'product.category', 'product.uom', 'product.packingType',
            'sourceStockInItem', 'sourceStockInItem.warehouseRow', 'warehouseRow',
        ]);

        if ($request->filled('selected_ids')) {
            $selectedIds = is_array($request->selected_ids) ? $request->selected_ids : explode(',', $request->selected_ids);
            $query->whereIn('id', $selectedIds);
        }

        // Apply same filters as index
        if ($request->filled('source_type')) {
            $query->whereHas('stockOut', fn($q) => $q->where('source_type', $request->source_type));
        }
        if ($request->filled('warehouse_id')) {
            $query->whereHas('stockOut', fn($q) => $q->where('warehouse_id', $request->warehouse_id));
        }
        if ($request->filled('customer_id')) {
            $query->whereHas('stockOut', fn($q) => $q->where('customer_id', $request->customer_id));
        }
        if ($request->filled('product_id')) {
            $query->where('product_id', $request->product_id);
        }
        if ($request->filled('product_group_id')) {
            $groupId = $request->product_group_id;
            $query->whereHas('product', fn($q) => $q->where('product_group_id', $groupId));
        }
        if ($request->filled('dispatch_no')) {
            $dispatchNos = (array) $request->dispatch_no;
            $query->whereHas('stockOut', fn($q) => $q->whereIn('dispatched_invoice_no', $dispatchNos));
        }
        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->date_to);
        }
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->whereHas('stockOut', function ($sq) use ($search) {
                    $sq->where('vehicle_no', 'like', "%{$search}%")
                        ->orWhere('vehicle_size', 'like', "%{$search}%")
                        ->orWhere('driver_name', 'like', "%{$search}%")
                        ->orWhere('driver_mobile', 'like', "%{$search}%")
                        ->orWhere('dispatched_invoice_no', 'like', "%{$search}%")
                        ->orWhere('delivery_no', 'like', "%{$search}%")
                        ->orWhere('gatepass_no', 'like', "%{$search}%")
                        ->orWhere('remarks', 'like', "%{$search}%")
                        ->orWhereHas('customer', fn($tq) => $tq->where('name', 'like', "%{$search}%"))
                        ->orWhereHas('transporter', fn($tq) => $tq->where('name', 'like', "%{$search}%"))
                        ->orWhereHas('toWarehouse', fn($wq) => $wq->where('name', 'like', "%{$search}%"));
                })->orWhere('sap_batch', 'like', "%{$search}%")
                  ->orWhere('vendor_batch', 'like', "%{$search}%")
                  ->orWhereHas('product', fn($pq) => $pq->where('item_code', 'like', "%{$search}%")->orWhere('name', 'like', "%{$search}%"));
            });
        }

        $items = $query->latest()->get();

        $filename = 'outbound_stock_' . date('Y-m-d_His') . '.csv';
        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
        ];

        $csv = fopen('php://memory', 'w');
        fputcsv($csv, [
            'Date', 'Item Code', 'Product Name', 'Type', 'Warehouse',
            'Category', 'UOM', 'Packing', 'Pack Size',
            'Units Dispatched', 'Dispatch Qty', 'Pallets',
            'Customer / Destination', 'Transporter', 'Vehicle No',
            'Driver Name', 'Vehicle In Time', 'Vehicle Out Time',
            'Dispatched Invoice', 'PO', 'IBD', 'STO',
            'SAP Batch', 'Vendor Batch', 'MFG Date', 'Expiry Date',
            'Remarks'
        ]);

        foreach ($items as $item) {
            $dateVal = $item->created_at ? (method_exists($item->created_at, 'format') ? $item->created_at->format('d.m.Y h:i A') : $item->created_at) : '';
            $type = optional($item->stockOut)->source_type === 'sale' ? 'Sale' : (optional($item->stockOut)->source_type === 'transfer' ? 'Transfer' : '');

            $sourceItem = $item->sourceStockInItem;
            $row = $item->warehouseRow ?: optional($sourceItem)->warehouseRow;
            $whId = $item->warehouse_id;

            $warehouseDisplay = optional($item->warehouse)->name ?? '';
            if ($row) {
                $palletNum = $item->pallet_position;
                $rowKey = $whId . '-' . $row->row_name;
                $letter = $rowLetterMap[$rowKey] ?? '';
                
                if ($letter && $palletNum !== null) {
                    $wp = substr(\App\Models\Warehouse::getPrefix($whId, optional($item->warehouse)->name, $row->row_name ?? null), 1);
                    $psPadded = str_pad($palletNum, $rowDigitsMap[$rowKey] ?? 3, '0', STR_PAD_LEFT);
                    $rowNameStr = $row->row_name ?? '';
                    $wName = (strpos($rowNameStr, '.') !== false) ? explode('.', $rowNameStr)[0] : "W{$wp}";
                    $warehouseDisplay = "{$wName}.{$letter}{$psPadded}";
                } elseif ($row->row_name) {
                    $warehouseDisplay = $row->row_name;
                }
            }

            fputcsv($csv, [
                $dateVal,
                optional($item->product)->item_code ?? '',
                optional($item->product)->name ?? '',
                $type,
                $warehouseDisplay,
                optional(optional($item->product)->category)->name ?? '',
                optional(optional($item->product)->uom)->name ?? '',
                optional(optional($item->product)->packingType)->name ?? '',
                $item->pack_size_snapshot,
                $item->units_dispatch,
                $item->dispatch_quantity,
                $item->pallets_returned,
                optional($item->stockOut->customer)->name ?? optional($item->stockOut->toWarehouse)->name ?? '',
                optional($item->stockOut->transporter)->name ?? '',
                optional($item->stockOut)->vehicle_no ?? '',
                optional($item->stockOut)->driver_name ?? '',
                optional($item->stockOut)->vehicle_in_time ? (method_exists(optional($item->stockOut)->vehicle_in_time, 'format') ? optional($item->stockOut)->vehicle_in_time->format('d.m.Y h:i A') : date('d.m.Y h:i A', strtotime(optional($item->stockOut)->vehicle_in_time))) : '',
                optional($item->stockOut)->vehicle_out_time ? (method_exists(optional($item->stockOut)->vehicle_out_time, 'format') ? optional($item->stockOut)->vehicle_out_time->format('d.m.Y h:i A') : date('d.m.Y h:i A', strtotime(optional($item->stockOut)->vehicle_out_time))) : '',
                optional($item->stockOut)->dispatched_invoice_no ?? '',
                $item->po_no ?? optional($item->sourceStockInItem)->po_no ?? '',
                $item->ibd_no ?? optional($item->sourceStockInItem)->ibd_no ?? '',
                $item->sto_no ?? '',
                $item->sap_batch ?? optional($item->sourceStockInItem)->sap_batch ?? '',
                $item->vendor_batch ?? optional($item->sourceStockInItem)->vendor_batch ?? '',
                $item->mfg_date ? (method_exists($item->mfg_date, 'format') ? $item->mfg_date->format('d.m.Y') : $item->mfg_date) : '',
                $item->expiry_date ? (method_exists($item->expiry_date, 'format') ? $item->expiry_date->format('d.m.Y') : $item->expiry_date) : '',
                optional($item->stockOut)->remarks ?? '',
            ]);
        }

        rewind($csv);
        $content = stream_get_contents($csv);
        fclose($csv);

        return response()->streamDownload(function () use ($content) {
            echo $content;
        }, $filename, $headers);
    }

    public function downloadTemplate()
    {
        $filename = 'outbound_stock_import_template.csv';
        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
        ];

        $callback = function () {
        $file = fopen('php://output', 'w');
        fputcsv($file, [
            'Item Code', 'Product Name', 'Warehouse', 'Type',
            'Units Dispatched', 'Customer', 'Transporter', 'Vehicle No', 'Driver Name', 'Vehicle In Time', 'Vehicle Out Time',
            'PO', 'IBD', 'STO',
            'SAP Batch', 'Vendor Batch', 'MFG Date', 'Expiry Date', 'Remarks'
        ]);
        fputcsv($file, [
            '001', 'Sample Product', '', 'sale',
            '100', 'Customer A', 'Transporter X', 'XYZ-123', 'John Doe', '2024-01-15 10:00', '2024-01-15 11:30', 'PO-001', 'IBD-001', '',
            '', '', '2024-01-15', '2025-01-15', ''
        ]);
        fputcsv($file, [
            '002', 'Sample Product 2', 'Main Warehouse', 'transfer',
            '50', '', '', '', '', '', '', 'PO-002', '', 'STO-001',
            '', '', '', '', ''
        ]);
        fclose($file);
    };

        return response()->stream($callback, 200, $headers);
    }

    public function importForm()
    {
        return view('outbound.import', [
            'warehouses' => Warehouse::where('status', 1)->orderBy('name')->get(),
        ]);
    }

    public function importStore(Request $request)
    {
        $request->validate([
            'csv_file' => 'required|file|mimes:csv,txt',
            'warehouse_id' => 'nullable|exists:warehouses,id',
        ]);

        $file = $request->file('csv_file');
        $path = $file->getRealPath();
        $handle = fopen($path, 'r');

        $rawHeaders = fgetcsv($handle);
        if (!$rawHeaders) {
            fclose($handle);
            return back()->with('error', 'Could not read CSV headers.');
        }

        $csvHeaders = array_map(fn($h) => trim(preg_replace('/^\xEF\xBB\xBF/', '', $h)), $rawHeaders);

        $fieldAliases = [
            'Item Code'        => ['Item Code', 'item_code', 'ItemCode', 'Code'],
            'Units Dispatched' => ['Units Dispatched', 'units_dispatch', 'Units Dispatch', 'Dispatch Units'],
            'Type'             => ['Type', 'type', 'Source Type', 'source_type', 'Outbound Type'],
            'PO'               => ['PO', 'po', 'po_no', 'PO No'],
            'IBD'              => ['IBD', 'ibd', 'ibd_no', 'IBD No'],
            'STO'              => ['STO', 'sto', 'sto_no', 'STO No'],
            'SAP Batch'        => ['SAP Batch', 'sap_batch', 'SapBatch', 'Batch'],
            'Vendor Batch'     => ['Vendor Batch', 'vendor_batch', 'VendorBatch'],
            'MFG Date'         => ['MFG Date', 'mfg_date', 'MfgDate', 'Manufacturing Date'],
            'Expiry Date'      => ['Expiry Date', 'expiry_date', 'ExpiryDate', 'Exp Date'],
            'Pallets'          => ['Pallets', 'pallets', 'pallets_returned', 'Pallets Returned'],
            'Customer'         => ['Customer', 'customer', 'Customer Name', 'Customer / Destination'],
            'Transporter'      => ['Transporter', 'transporter', 'Transporter Name'],
            'Vehicle No'       => ['Vehicle No', 'vehicle_no', 'Vehicle Number'],
            'Driver Name'      => ['Driver Name', 'driver_name', 'Driver'],
            'Vehicle In Time'  => ['Vehicle In Time', 'vehicle_in_time', 'In Time'],
            'Vehicle Out Time' => ['Vehicle Out Time', 'vehicle_out_time', 'Out Time'],
            'Remarks'          => ['Remarks', 'remarks', 'Notes', 'Comment'],
            'Warehouse'        => ['Warehouse', 'warehouse', 'Warehouse Name', 'WH'],
        ];

        $headerMap = [];
        foreach ($fieldAliases as $field => $aliases) {
            $pos = false;
            foreach ($aliases as $alias) {
                $idx = array_search($alias, $csvHeaders);
                if ($idx === false) $idx = array_search(strtolower($alias), array_map('strtolower', $csvHeaders));
                if ($idx !== false) {
                    $pos = $idx;
                    break;
                }
            }
            if ($pos !== false) {
                $headerMap[$field] = $pos;
            }
        }

        if (!isset($headerMap['Item Code'])) {
            fclose($handle);
            return back()->with('error', 'Missing required column "Item Code". Found: ' . implode(', ', $csvHeaders));
        }
        if (!isset($headerMap['Units Dispatched'])) {
            fclose($handle);
            return back()->with('error', 'Missing required column "Units Dispatched". Found: ' . implode(', ', $csvHeaders));
        }

        $errors = [];
        $imported = 0;
        $skipped = 0;
        $csvRows = [];
        $allProducts = Product::where('status', 1)->get()->keyBy('item_code');
        $allWarehouses = Warehouse::where('status', 1)->get();

        $getCell = function($row, $field) use ($headerMap) {
            if (!isset($headerMap[$field])) return '';
            $idx = $headerMap[$field];
            $val = trim($row[$idx] ?? '');
            return mb_convert_encoding($val, 'UTF-8', 'UTF-8, ISO-8859-1, Windows-1252');
        };

        $rowNum = 1;
        while (($row = fgetcsv($handle)) !== false) {
            $rowNum++;
            if (count($row) <= 1 && ($row[0] === null || trim($row[0]) === '')) continue;

            $itemCode = $getCell($row, 'Item Code');
            $units = $getCell($row, 'Units Dispatched');
            $rowErrors = [];

            if (empty($itemCode)) $rowErrors[] = 'Missing Item Code';
            if (empty($units) || !is_numeric($units) || (float) $units <= 0) $rowErrors[] = 'Invalid Units Dispatched (must be > 0)';

            $product = null;
            if (!empty($itemCode)) {
                $product = $allProducts->get($itemCode);
                if (!$product) $rowErrors[] = "Product '{$itemCode}' not found";
            }

            if (!empty($rowErrors)) {
                $errors[] = "Row {$rowNum}: " . implode('; ', $rowErrors);
                $skipped++;
                continue;
            }

            $type = strtolower($getCell($row, 'Type'));
            if (!in_array($type, ['sale', 'transfer', ''])) $type = 'sale';

            $warehouseName = $getCell($row, 'Warehouse');
            $warehouseId = null;
            if (!empty($warehouseName)) {
                $matchedWh = Warehouse::resolveByNameOrAlias($warehouseName, $allWarehouses);
                $warehouseId = $matchedWh ? $matchedWh->id : null;
                if (!$warehouseId) {
                    $errors[] = "Row {$rowNum}: Warehouse '{$warehouseName}' not found";
                    $skipped++;
                    continue;
                }
            }

            $csvRows[] = [
                'product'       => $product,
                'units'         => (float) $units,
                'type'          => $type ?: 'sale',
                'customer'      => $getCell($row, 'Customer'),
                'transporter'   => $getCell($row, 'Transporter'),
                'vehicle_no'    => $getCell($row, 'Vehicle No'),
                'driver_name'   => $getCell($row, 'Driver Name'),
                'vehicle_in_time' => $getCell($row, 'Vehicle In Time'),
                'vehicle_out_time'=> $getCell($row, 'Vehicle Out Time'),
                'warehouse_id'  => $warehouseId,
                'po_no'         => $getCell($row, 'PO'),
                'ibd_no'        => $getCell($row, 'IBD'),
                'sto_no'        => $getCell($row, 'STO'),
                'sap_batch'     => $getCell($row, 'SAP Batch'),
                'vendor_batch'  => $getCell($row, 'Vendor Batch'),
                'mfg_date'      => $getCell($row, 'MFG Date'),
                'expiry_date'   => $getCell($row, 'Expiry Date'),
                'remarks'       => $getCell($row, 'Remarks'),
            ];
        }

        fclose($handle);

        if (count($csvRows) === 0) {
            return back()->with('error', 'No valid rows found in CSV');
        }

        try {
            DB::transaction(function () use ($csvRows, $request, &$imported, &$skipped, &$errors) {
                $allCustomers = \App\Models\Customer::where('status', 1)->get();
                $allTransporters = \App\Models\Transporter::where('status', 1)->get();
                
                $groupedRows = [];
                foreach ($csvRows as $item) {
                    $customerName = trim($item['customer'] ?? '');
                    $groupKey = $item['type'] . '|' . $customerName;
                    $groupedRows[$groupKey][] = $item;
                }

                foreach ($groupedRows as $groupKey => $rows) {
                    $stockOut = null;
                    $customerId = null;
                    $transporterId = null;
                    
                    $parts = explode('|', $groupKey, 2);
                    $customerName = $parts[1] ?? '';

                    if ($customerName !== '') {
                        $matchedCustomer = $allCustomers->first(function($c) use ($customerName) {
                            return strtolower($c->name) === strtolower($customerName) || $c->id == $customerName;
                        });
                        $customerId = $matchedCustomer ? $matchedCustomer->id : null;
                    }
                    
                    $transporterName = $rows[0]['transporter'] ?? '';
                    if ($transporterName !== '') {
                        $matchedTransporter = $allTransporters->first(function($t) use ($transporterName) {
                            return strtolower($t->name) === strtolower($transporterName) || $t->id == $transporterName;
                        });
                        $transporterId = $matchedTransporter ? $matchedTransporter->id : null;
                    }

                    foreach ($rows as $item) {
                        $product   = $item['product'];
                        $units     = $item['units'];
                        $packSize  = (float) $product->pack_size;
                        $type      = $item['type'];

                    // Find available stock batches (FIFO)
                    $batchQuery = StockInItem::where('product_id', $product->id)
                        ->where('balance_quantity', '>', 0);

                    if ($type === 'sale') {
                        $batchQuery->where(function ($q) {
                            $q->where('block_stock', false)
                              ->where('quality_clearance', '!=', 'rejected')
                              ->where(function ($q2) {
                                  $q2->whereNull('expiry_date')
                                     ->orWhere('expiry_date', '>=', now()->toDateString());
                              })
                              ->orWhere('allow_expired_sale', true);
                        });
                    }

                    $whId = $item['warehouse_id'] ?? $request->warehouse_id;
                    if ($whId) {
                        $batchQuery->where('warehouse_id', $whId);
                    }

                    $batches = $batchQuery->lockForUpdate()->get();
                    $batches = $this->sortOutboundBatches($batches, $item['po_no'] ?? null, $item['ibd_no'] ?? null);

                    if ($batches->isEmpty()) {
                        $errors[] = "No available stock for '{$product->name}'";
                        $skipped++;
                        continue;
                    }

                    // Pre-check total available units BEFORE deducting so insufficient stock never commits partial deductions
                    $totalAvailableUnits = 0;
                    foreach ($batches as $b) {
                        $p = (float) $b->pack_size_snapshot;
                        if ($p > 0) {
                            $totalAvailableUnits += floor($b->balance_quantity / $p);
                        }
                    }
                    if ($totalAvailableUnits < $units) {
                        $short = $units - $totalAvailableUnits;
                        $errors[] = "Insufficient stock for '{$product->name}'. Available: {$totalAvailableUnits}, Requested: {$units} (need {$short} more units).";
                        $skipped++;
                        continue;
                    }

                    $parseDateTime = function ($val) {
                        if (empty($val)) return null;
                        $val = trim((string) $val);
                        if (preg_match('/^\d{4}-\d{2}-\d{2}/', $val)) {
                            $ts = strtotime($val);
                            return $ts ? date('Y-m-d H:i:s', $ts) : null;
                        }
                        if (preg_match('/^(\d{1,2})[.\/](\d{1,2})[.\/](\d{2,4})(?:\s+(\d{1,2}):(\d{2})(?::(\d{2}))?(?:\s*(AM|PM))?)?$/i', $val, $m)) {
                            $y = strlen($m[3]) === 2 ? '20' . $m[3] : $m[3];
                            $p1 = (int) $m[1];
                            $p2 = (int) $m[2];
                            if ($p2 > 12 && $p1 <= 12) {
                                $mo = str_pad((string) $p1, 2, '0', STR_PAD_LEFT);
                                $d = str_pad((string) $p2, 2, '0', STR_PAD_LEFT);
                            } else {
                                $d = str_pad((string) $p1, 2, '0', STR_PAD_LEFT);
                                $mo = str_pad((string) $p2, 2, '0', STR_PAD_LEFT);
                            }
                            $h = isset($m[4]) ? (int) $m[4] : 0;
                            if (!empty($m[7])) {
                                $ampm = strtoupper($m[7]);
                                if ($ampm === 'PM' && $h < 12) $h += 12;
                                if ($ampm === 'AM' && $h === 12) $h = 0;
                            }
                            $hh = str_pad((string) $h, 2, '0', STR_PAD_LEFT);
                            $ii = isset($m[5]) ? str_pad($m[5], 2, '0', STR_PAD_LEFT) : '00';
                            $ss = isset($m[6]) ? str_pad($m[6], 2, '0', STR_PAD_LEFT) : '00';
                            return checkdate((int) $mo, (int) $d, (int) $y) ? "{$y}-{$mo}-{$d} {$hh}:{$ii}:{$ss}" : null;
                        }
                        $ts = strtotime($val);
                        return $ts ? date('Y-m-d H:i:s', $ts) : null;
                    };

                    $unitsRemaining = $units;
                    $warehouseId = null;

                    foreach ($batches as $batch) {
                        if ($unitsRemaining <= 0) break;

                        $pack = (float) $batch->pack_size_snapshot;
                        if ($pack <= 0) continue;

                        $batchAvailableUnits = floor($batch->balance_quantity / $pack);
                        if ($batchAvailableUnits <= 0) continue;

                        $unitsToTake = min($unitsRemaining, $batchAvailableUnits);
                        $qtyToTake = $unitsToTake * $pack;

                        $warehouseId = $batch->warehouse_id;

                        $batch->decrement('balance_quantity', $qtyToTake);

                        // Create StockOut header on first item for this Customer
                        if (!$stockOut) {
                            $invoiceNo = $this->generateDispatchedInvoiceNo();
                            $stockOut = StockOut::create([
                                'user_id'               => auth()->id(),
                                'source_type'           => $type === 'sale' ? 'sale' : 'transfer',
                                'customer_id'           => $customerId,
                                'transporter_id'        => $transporterId,
                                'vehicle_no'            => $rows[0]['vehicle_no'] ?? null,
                                'driver_name'           => $rows[0]['driver_name'] ?? null,
                                'vehicle_in_time'       => $parseDateTime($rows[0]['vehicle_in_time'] ?? null),
                                'vehicle_out_time'      => $parseDateTime($rows[0]['vehicle_out_time'] ?? null),
                                'warehouse_id'          => $warehouseId,
                                'dispatched_invoice_no' => $invoiceNo,
                                'shipment_type'         => 'manual',
                                'remarks'               => $item['remarks'] ?: 'Imported via CSV on ' . now()->format('d.m.Y H:i'),
                            ]);
                        }

                        $maxPerPallet = $batch->product?->cartons_per_pallet ?? null;
                        $palletDeductions = [];

                        if ($maxPerPallet && $maxPerPallet > 0 && $batch->pallets_used > 0) {
                            $preDecrementBalance = $batch->balance_quantity + $qtyToTake;
                            $originalBalance = $batch->balance_quantity;
                            $batch->balance_quantity = $preDecrementBalance;
                            $currentPallets = $batch->getPalletBalances();
                            $batch->balance_quantity = $originalBalance;
                            
                            $remTake = $qtyToTake;
                            foreach ($currentPallets as $pIdx => $pQty) {
                                if ($remTake <= 0) break;
                                if ($pQty <= 0) continue;
                                
                                $takeHere = min($remTake, $pQty);
                                $remTake -= $takeHere;
                                $currentPallets[$pIdx] -= $takeHere;
                                
                                $palletDeductions[] = [
                                    'position' => $batch->pallet_start !== null ? ($batch->pallet_start + $pIdx) : null,
                                    'qty' => $takeHere,
                                    'units' => $takeHere / $pack
                                ];
                            }
                        } else {
                            $palletDeductions[] = [
                                'position' => null,
                                'qty' => $qtyToTake,
                                'units' => $unitsToTake
                            ];
                        }
                        
                        foreach ($palletDeductions as $deduction) {
                            StockOutItem::create([
                                'stock_out_id'        => $stockOut->id,
                                'stock_in_item_id'    => $batch->id,
                                'product_id'          => $batch->product_id,
                                'warehouse_id'        => $batch->warehouse_id,
                                'warehouse_row_id'    => $batch->warehouse_row_id,
                                'sap_batch'           => $batch->sap_batch,
                                'vendor_batch'        => $batch->vendor_batch,
                                'units_dispatch'      => $deduction['units'],
                                'pack_size_snapshot'  => $pack,
                                'dispatch_quantity'   => $deduction['qty'],
                                'po_no'               => $item['po_no'] ?: $batch->po_no,
                                'ibd_no'              => $item['ibd_no'] ?: $batch->ibd_no,
                                'sto_no'              => $item['sto_no'],
                                'mfg_date'            => $batch->mfg_date,
                                'expiry_date'         => $batch->expiry_date,
                                'pallets_returned'    => 1,
                                'pallet_position'     => $deduction['position'],
                                'remarks'             => null,
                            ]);
                        }

                        $unitsRemaining -= $unitsToTake;
                    }

                    if ($unitsRemaining > 0) {
                        $errors[] = "Insufficient stock for '{$product->name}'. Need {$unitsRemaining} more units.";
                        $skipped++;
                        continue;
                    }

                    $imported++;
                }
                } // End foreach groupedRows
            });

            $message = "Dispatched {$imported} product(s)";
            if ($request->warehouse_id) $message .= " from warehouse: " . Warehouse::find($request->warehouse_id)->name;
            if ($skipped > 0) $message .= ". {$skipped} skipped.";
            if ($errors) $message .= ". " . implode(' | ', array_slice($errors, 0, 10));

            return redirect()->route('outbound.index')->with('success', $message);

        } catch (\Exception $e) {
            return back()->with('error', 'Import failed: ' . $e->getMessage());
        }
    }

    public function previewPicks(Request $request)
    {
        $items = $request->input('items', []);
        $activeRowIndex = $request->input('active_row_index', 0);
        $outboundType = $request->input('outbound_type', 'customer');

        if (empty($items)) {
            return response()->json(['success' => true, 'allocations' => []]);
        }

        // Keep track of remaining balance for each batch dynamically across all items in the form
        $simulatedBalances = []; // stock_in_item_id => remaining_quantity

        $activeAllocations = [];
        $activeUnits = 0;

        foreach ($items as $idx => $itemData) {
            $productId = $itemData['product_id'] ?? null;
            $warehouseId = $itemData['warehouse_id'] ?? null;
            $units = (float) ($itemData['units_dispatch'] ?? 0);

            // Manual override fields for the active row
            $manualRowId = !empty($itemData['warehouse_row_id']) ? (int) $itemData['warehouse_row_id'] : null;

            if (!$productId || $units <= 0) {
                continue;
            }

            $product = Product::find($productId);
            if (!$product) continue;

            // Fetch available batches
            $batchQuery = StockInItem::where('product_id', $productId)
                ->where('balance_quantity', '>', 0);

            if ($warehouseId && $warehouseId !== 'auto') {
                $batchQuery->where('warehouse_id', $warehouseId);
            }

            if ($outboundType === 'customer') {
                $batchQuery->where(function ($q) {
                    $q->where('block_stock', false)
                      ->where('quality_clearance', '!=', 'rejected')
                      ->where(function ($q2) {
                          $q2->whereNull('expiry_date')
                             ->orWhere('expiry_date', '>=', now()->toDateString());
                      })
                      ->orWhere('allow_expired_sale', true);
                });
            }

            $batches = $batchQuery->get();
            if ($batches->isEmpty()) continue;

            // Sort batches using optimized helper
            $userPo = $itemData['po_no'] ?? null;
            $userIbd = $itemData['ibd_no'] ?? null;
            $batches = $this->sortOutboundBatches($batches, $userPo, $userIbd);

            // If manual override is set, prioritize batches in that row
            if ($idx == $activeRowIndex && $manualRowId) {
                $batches = $batches->sortBy(function($b) use ($manualRowId) {
                    return $b->warehouse_row_id == $manualRowId ? 0 : 1;
                });
            }

            $unitsRemaining = $units;
            $allocations = [];

            // Helper to get pallet name
            $getPalletNameLocal = function($row, $palletStart, $offsetIndex) {
                if (!$row || !$palletStart) return '-';
                $rowName = $row->row_name;
                $parts = preg_split('/ to /i', $rowName);
                $firstPallet = $parts[0];
                if (preg_match('/^(.*?)(\d+)$/', $firstPallet, $matches)) {
                    $prefix = $matches[1];
                    $startNum = (int)$matches[2];
                    $actualNum = $startNum + $palletStart - 1 + $offsetIndex;
                    $digits = strlen($matches[2]);
                    return $prefix . sprintf("%0{$digits}d", $actualNum);
                }
                return $rowName . ' - P' . ($palletStart + $offsetIndex);
            };

            foreach ($batches as $batch) {
                if ($unitsRemaining <= 0) break;

                $pack = (float) $batch->pack_size_snapshot;
                if ($pack <= 0) continue;

                // Initialize or read simulated remaining quantity
                if (!isset($simulatedBalances[$batch->id])) {
                    $simulatedBalances[$batch->id] = (float) $batch->balance_quantity;
                }

                $availableUnits = floor($simulatedBalances[$batch->id] / $pack);
                if ($availableUnits <= 0) continue;

                $unitsToTake = min($unitsRemaining, $availableUnits);
                $qtyToTake = $unitsToTake * $pack;

                // Update simulated balance
                $simulatedBalances[$batch->id] -= $qtyToTake;

                // Determine pallets affected
                $maxPerPallet = $batch->product?->cartons_per_pallet ?? null;
                $palletNames = [];

                if ($maxPerPallet && $maxPerPallet > 0 && $batch->pallets_used > 0) {
                    // Reconstruct pallet balances
                    $preDecrementBalance = $simulatedBalances[$batch->id] + $qtyToTake;
                    $originalBalance = $batch->balance_quantity;
                    $batch->balance_quantity = $preDecrementBalance;
                    $currentPallets = $batch->getPalletBalances();
                    $batch->balance_quantity = $originalBalance;

                    $remTake = $qtyToTake;
                    foreach ($currentPallets as $pIdx => $pQty) {
                        if ($remTake <= 0) break;
                        if ($pQty <= 0) continue;

                        $takeHere = min($remTake, $pQty);
                        $remTake -= $takeHere;

                        $palletNames[] = $getPalletNameLocal($batch->warehouseRow, $batch->pallet_start, $pIdx);
                    }
                } else {
                    $palletNames[] = 'General Pallet';
                }

                $isNearExpiry = false;
                if ($batch->expiry_date) {
                    $expiry = \Carbon\Carbon::parse($batch->expiry_date);
                    if ($expiry->isBefore(now()->addMonths(3))) {
                        $isNearExpiry = true;
                    }
                }

                $allocations[] = [
                    'row_id'         => $batch->warehouse_row_id,
                    'warehouse_name' => optional($batch->warehouse)->name ?? 'Unassigned',
                    'row_name'       => optional($batch->warehouseRow)->row_name ?? 'Unassigned',
                    'pallet_start'   => $batch->pallet_start,
                    'pallet_names'   => $palletNames,
                    'units'          => $unitsToTake,
                    'qty'            => round($unitsToTake * $pack, 2),
                    'po_no'          => $batch->po_no ?: '-',
                    'ibd_no'         => $batch->ibd_no ?: '-',
                    'sap_batch'      => $batch->sap_batch ?: '-',
                    'vendor_batch'   => $batch->vendor_batch ?: '-',
                    'mfg_date'       => $batch->mfg_date ? (is_object($batch->mfg_date) ? $batch->mfg_date->format('d.m.Y') : (string)$batch->mfg_date) : '-',
                    'expiry_date'    => $batch->expiry_date ? (is_object($batch->expiry_date) ? $batch->expiry_date->format('d.m.Y') : (string)$batch->expiry_date) : '-',
                    'is_near_expiry' => $isNearExpiry,
                    'type'           => ($idx == $activeRowIndex && $manualRowId && $batch->warehouse_row_id == $manualRowId) ? 'manual' : 'new',
                ];

                $unitsRemaining -= $unitsToTake;
            }

            // ── GROUP ALLOCATIONS BY WAREHOUSE + ROW + PO + IBD + BATCH ──────
            $groupedAllocations = [];
            foreach ($allocations as $alloc) {
                $key = $alloc['warehouse_name'] . '_' . $alloc['row_id'] . '_' . $alloc['po_no'] . '_' . $alloc['ibd_no'] . '_' . $alloc['sap_batch'] . '_' . $alloc['vendor_batch'];
                if (!isset($groupedAllocations[$key])) {
                    $groupedAllocations[$key] = [
                        'row_id'          => $alloc['row_id'],
                        'warehouse_name'  => $alloc['warehouse_name'],
                        'row_name'        => $alloc['row_name'],
                        'pallet_start'    => $alloc['pallet_start'],
                        'pallet_names'    => [],
                        'units'           => 0,
                        'qty'             => 0,
                        'po_no'           => $alloc['po_no'],
                        'ibd_no'          => $alloc['ibd_no'],
                        'sap_batch'       => $alloc['sap_batch'],
                        'vendor_batch'    => $alloc['vendor_batch'],
                        'mfg_date'        => $alloc['mfg_date'],
                        'expiry_date'     => $alloc['expiry_date'],
                        'has_near_expiry' => false,
                        'has_long_expiry' => false,
                        'type'            => $alloc['type']
                    ];
                }
                
                $groupedAllocations[$key]['units'] += $alloc['units'];
                $groupedAllocations[$key]['qty'] += $alloc['qty'];
                $groupedAllocations[$key]['pallet_names'] = array_unique(array_merge($groupedAllocations[$key]['pallet_names'], $alloc['pallet_names']));
                
                if ($alloc['is_near_expiry']) {
                    $groupedAllocations[$key]['has_near_expiry'] = true;
                } else {
                    $groupedAllocations[$key]['has_long_expiry'] = true;
                }
            }

            if ($idx == $activeRowIndex) {
                $activeAllocations = array_values($groupedAllocations);
                $activeUnits = $units;
            }
        }

        return response()->json([
            'success' => true,
            'allocations' => $activeAllocations,
            'units' => $activeUnits,
        ]);
    }

    public function getItems($stockOutId)
    {
        $stockOut = StockOut::with([
            'items.product.category',
            'items.product.uom',
            'items.product.packingType',
            'items.warehouse',
            'items.warehouseRow',
            'customer',
            'warehouse',
            'transporter'
        ])->findOrFail($stockOutId);

        $getPalletCode = function($row, $palletPos) {
            if (!$row) return 'Unassigned';
            $rowName = $row->row_name;
            if (!$palletPos) return $rowName;

            // Extract first part of row name e.g. "Row A001 to A010" -> "Row A001" or "A001 to A010" -> "A001"
            $parts = preg_split('/ to /i', $rowName);
            $firstPallet = trim($parts[0]);

            if (preg_match('/^(.*?)(\d+)$/', $firstPallet, $matches)) {
                $prefix = $matches[1];
                $startNum = (int)$matches[2];
                $actualNum = $startNum + (int)$palletPos - 1;
                $digits = strlen($matches[2]);
                return $prefix . sprintf("%0{$digits}d", $actualNum);
            }
            return 'Pallet ' . $palletPos;
        };

        $items = $stockOut->items->map(function($item) use ($getPalletCode) {
            $item->pallet_code_display = $getPalletCode($item->warehouseRow, $item->pallet_position);
            return $item;
        });

        return response()->json($items);
    }
}
