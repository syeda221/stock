<?php

namespace App\Http\Controllers;

use App\Models\StockIn;
use App\Models\StockOut;
use App\Models\Warehouse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ReportController extends Controller
{
    public function inbound(Request $request)
    {
        $query = StockIn::with(['vendor', 'warehouse', 'transporter', 'arrivedFrom', 'items.product'])
            ->where('source_type', 'inbound'); // Only inbound transactions, not opening stock

        // Apply filters
        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->date_to);
        }

        if ($request->filled('vendor_id')) {
            $query->where('vendor_id', $request->vendor_id);
        }

        if ($request->filled('warehouse_id')) {
            $query->where('warehouse_id', $request->warehouse_id);
        }

        // Multiple invoice filter (handles array, comma-separated string, or single string)
        if ($request->filled('inbound_invoice') || $request->filled('invoice_no')) {
            $rawInvoices = (array) ($request->inbound_invoice ?? $request->invoice_no);
            $cleanInvoices = [];
            foreach ($rawInvoices as $item) {
                if (is_string($item)) {
                    foreach (explode(',', $item) as $part) {
                        $trimmed = trim($part);
                        if ($trimmed !== '') {
                            $cleanInvoices[] = $trimmed;
                        }
                    }
                }
            }
            if (!empty($cleanInvoices)) {
                $query->where(function($q) use ($cleanInvoices) {
                    $q->whereIn('inbound_invoice_no', $cleanInvoices)
                      ->orWhereIn('dispatched_invoice_no', $cleanInvoices);
                    foreach ($cleanInvoices as $inv) {
                        $q->orWhere('inbound_invoice_no', 'like', '%' . $inv . '%')
                          ->orWhere('dispatched_invoice_no', 'like', '%' . $inv . '%');
                    }
                });
            }
        }

        // Filter by QC status (quality_clearance)
        if ($request->filled('qc_status')) {
            $query->whereHas('items', function($q) use ($request) {
                $q->where('quality_clearance', $request->qc_status);
            });
        }

        // Get paginated results
        $stockIns = $query->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc')
            ->paginate(20);

        // Calculate summary statistics
        $baseQuery = StockIn::where('source_type', 'inbound');

        // Apply same filters for summary
        if ($request->filled('date_from')) {
            $baseQuery->whereDate('created_at', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $baseQuery->whereDate('created_at', '<=', $request->date_to);
        }
        if ($request->filled('vendor_id')) {
            $baseQuery->where('vendor_id', $request->vendor_id);
        }
        if ($request->filled('warehouse_id')) {
            $baseQuery->where('warehouse_id', $request->warehouse_id);
        }
        if ($request->filled('inbound_invoice') || $request->filled('invoice_no')) {
            $rawInvoices = (array) ($request->inbound_invoice ?? $request->invoice_no);
            $cleanInvoices = [];
            foreach ($rawInvoices as $item) {
                if (is_string($item)) {
                    foreach (explode(',', $item) as $part) {
                        $trimmed = trim($part);
                        if ($trimmed !== '') {
                            $cleanInvoices[] = $trimmed;
                        }
                    }
                }
            }
            if (!empty($cleanInvoices)) {
                $baseQuery->where(function($q) use ($cleanInvoices) {
                    $q->whereIn('inbound_invoice_no', $cleanInvoices)
                      ->orWhereIn('dispatched_invoice_no', $cleanInvoices);
                    foreach ($cleanInvoices as $inv) {
                        $q->orWhere('inbound_invoice_no', 'like', '%' . $inv . '%')
                          ->orWhere('dispatched_invoice_no', 'like', '%' . $inv . '%');
                    }
                });
            }
        }
        if ($request->filled('qc_status')) {
            $baseQuery->whereHas('items', function($q) use ($request) {
                $q->where('quality_clearance', $request->qc_status);
            });
        }

        // Get stock_in IDs for item calculations
        $stockInIds = $baseQuery->pluck('id');

        // Build items query with QC filter
        $itemsQuery = DB::table('stock_in_items')->whereIn('stock_in_id', $stockInIds);
        if ($request->filled('qc_status')) {
            $itemsQuery->where('quality_clearance', $request->qc_status);
        }

        $summary = [
            'total_entries' => $baseQuery->count(),
            'total_items' => $itemsQuery->sum('total_quantity'),
            'total_units' => $itemsQuery->sum('units_received'),
            'qc_pending' => DB::table('stock_in_items')
                ->whereIn('stock_in_id', $stockInIds)
                ->where('quality_clearance', 'pending')
                ->count(),
            'qc_approved' => DB::table('stock_in_items')
                ->whereIn('stock_in_id', $stockInIds)
                ->where('quality_clearance', 'approved')
                ->count(),
            'qc_rejected' => DB::table('stock_in_items')
                ->whereIn('stock_in_id', $stockInIds)
                ->where('quality_clearance', 'rejected')
                ->count(),
        ];

        // Get filter options
        $vendors = \App\Models\Vendor::orderBy('name', 'asc')->get();
        $warehouses = \App\Models\Warehouse::orderBy('name', 'asc')->get();

        $inboundInvoicesList = DB::table('stock_ins')
            ->whereNotNull('inbound_invoice_no')
            ->where('inbound_invoice_no', '!=', '')
            ->whereIn('source_type', ['inbound'])
            ->pluck('inbound_invoice_no')
            ->concat(
                DB::table('stock_ins')
                    ->whereNotNull('dispatched_invoice_no')
                    ->where('dispatched_invoice_no', '!=', '')
                    ->whereIn('source_type', ['inbound'])
                    ->pluck('dispatched_invoice_no')
            )
            ->unique()
            ->sort()
            ->values();

        return view('reports.inbound', compact('stockIns', 'summary', 'vendors', 'warehouses', 'inboundInvoicesList'));
    }

    /**
     * Reconcile per-pallet ledger balances against the item's actual remaining balance_quantity.
     * Drains any unaccounted deductions (e.g. dispatches with null/mismatched pallet_position)
     * sequentially from the earliest pallet upwards so Stock Ledger matches Warehouse Details.
     */
    private function reconcileLedgerPalletBalances(array $clones, float $actualTotalBalance): void
    {
        if (empty($clones)) {
            return;
        }

        if ($actualTotalBalance <= 0.0001) {
            foreach ($clones as $clone) {
                $clone->balance_quantity = 0;
            }
            return;
        }

        $sumTentative = 0.0;
        foreach ($clones as $clone) {
            $sumTentative += (float) $clone->balance_quantity;
        }

        if ($sumTentative > $actualTotalBalance + 0.0001) {
            $unaccountedOut = $sumTentative - $actualTotalBalance;
            foreach ($clones as $clone) {
                if ($unaccountedOut <= 0.0001) {
                    break;
                }
                $current = (float) $clone->balance_quantity;
                if ($current <= 0) {
                    continue;
                }
                $take = min($unaccountedOut, $current);
                $clone->balance_quantity = round($current - $take, 4);
                $unaccountedOut -= $take;
            }
        }
    }

    /**
     * Expand inbound stock items into per-pallet rows with FIFO dispatch/transfer
     * deductions and reconcile balances against each item's actual balance_quantity.
     * Shared by Stock Ledger and All Stocks summary so pallet counts always match.
     *
     * @param  \Illuminate\Support\Collection  $inboundData
     * @return \Illuminate\Support\Collection
     */
    private function expandLedgerInboundEntries($inboundData)
    {
        $dispatchSums = collect();
        $transferSums = collect();
        if ($inboundData->isNotEmpty()) {
            $itemIds = $inboundData->pluck('id')->unique();

            $dispatchSums = DB::table('stock_out_items')
                ->select('stock_in_item_id', 'pallet_position', DB::raw('SUM(units_dispatch) as units_out'), DB::raw('SUM(dispatch_quantity) as qty_out'))
                ->whereIn('stock_in_item_id', $itemIds)
                ->groupBy('stock_in_item_id', 'pallet_position')
                ->get()
                ->groupBy('stock_in_item_id');

            $transferSums = DB::table('stock_transfers')
                ->select('stock_in_item_id', DB::raw('SUM(quantity) as qty_out'))
                ->whereIn('stock_in_item_id', $itemIds)
                ->groupBy('stock_in_item_id')
                ->get()
                ->keyBy('stock_in_item_id');
        }

        // Build row-letter mapping and digits padding
        $rowLetterMap = \App\Models\WarehouseRow::getRowLetterMap();
        $rowDigitsMap = \App\Models\WarehouseRow::getRowDigitsMap();

        // Compute pallet positions per warehouse row and expand into per-pallet rows
        $rowPalletOffsets = [];
        $expandedInbound = collect();
        foreach ($inboundData as $entry) {
            $entry->pallet_end = null;
            $entry->warehouse_display = null;
            if ($entry->warehouse_id && $entry->row_name && ($entry->pallets_used ?? 0) > 0) {
                $rowKey = $entry->warehouse_id . '-' . $entry->row_name;
                if (!isset($rowPalletOffsets[$rowKey])) {
                    $rowPalletOffsets[$rowKey] = 0;
                }

                if ($entry->pallet_start !== null) {
                    $entry->pallet_end = $entry->pallet_start + $entry->pallets_used - 1;
                } else {
                    $entry->pallet_start = $rowPalletOffsets[$rowKey] + 1;
                    $entry->pallet_end = $rowPalletOffsets[$rowKey] + $entry->pallets_used;
                    $rowPalletOffsets[$rowKey] = $entry->pallet_end;
                }

                $mapKey = $entry->warehouse_id . '-' . $entry->row_name;
                $rowLetter = $rowLetterMap[$mapKey] ?? '';
                $whPrefix = \App\Models\Warehouse::getPrefix($entry->warehouse_id, $entry->warehouse_name, $entry->row_name);

                // Expand: one row per pallet with sequential carton fill
                $maxPerPallet = $entry->cartons_per_pallet ?? null;
                $totalUnits = (float) $entry->units;
                $totalQty = (float) $entry->quantity;
                $totalBalance = (float) $entry->balance_quantity;
                $remainingUnits = $totalUnits;
                $assignedQty = 0.0;

                $palletCapacity = (int) ($entry->pallet_capacity ?? 0);
                // Expand to the full pallet_end to ensure all units are distributed correctly (30 per pallet)
                // without dumping the remainder into the last pallet due to physical capacity constraints.
                $actualEnd = $entry->pallet_end;
                $numPallets = $actualEnd - $entry->pallet_start + 1;

                $itemDispatches = $dispatchSums->get($entry->id) ?? collect();
                $transferOutTotal = $transferSums->has($entry->id) ? (float) $transferSums->get($entry->id)->qty_out : 0;

                $palletClones = [];
                for ($p = $entry->pallet_start; $p <= $actualEnd; $p++) {
                    $clone = clone $entry;
                    $clone->pallet_start = $p;
                    $clone->pallet_end = $p;
                    $clone->pallets_used = 1;
                    $isLast = ($p == $actualEnd);

                    if ($maxPerPallet) {
                        $perPalletUnits = min($maxPerPallet, $remainingUnits);
                    } else {
                        $perPalletUnits = $numPallets > 0 ? $entry->units / $numPallets : $entry->units;
                    }
                    $ratio = $totalUnits > 0 ? $perPalletUnits / $totalUnits : 0;

                    $originalQty = $isLast ? $totalQty - $assignedQty : round($ratio * $totalQty, 4);

                    $palletDispatch = $itemDispatches->firstWhere('pallet_position', $p);
                    $qtyOut = $palletDispatch ? (float) $palletDispatch->qty_out : 0;

                    if ($transferOutTotal > 0) {
                        $canTake = min(max(0, $originalQty - $qtyOut), $transferOutTotal);
                        $qtyOut += $canTake;
                        $transferOutTotal -= $canTake;
                    }

                    $clone->units = $perPalletUnits;
                    $clone->quantity = $originalQty;
                    $clone->balance_quantity = max(0, $originalQty - $qtyOut);

                    $remainingUnits -= $perPalletUnits;
                    $assignedQty += $clone->quantity;

                    // Cap the displayed pallet number to the physical capacity to prevent fake locations like A011, A012
                    $displayP = ($palletCapacity > 0 && $p > $palletCapacity) ? $palletCapacity : $p;
                    $psPadded = str_pad($displayP, $rowDigitsMap[$mapKey] ?? 3, '0', STR_PAD_LEFT);
                    if ($rowLetter) {
                        $clone->warehouse_display = "{$whPrefix}.{$rowLetter}{$psPadded}";
                    } else {
                        $parts = preg_split('/ to /i', $entry->row_name);
                        $firstPallet = trim($parts[0]);
                        if (preg_match('/^(.*?)(\d+)$/', $firstPallet, $matches)) {
                            $prefix = $matches[1];
                            $startNum = (int)$matches[2];
                            $digits = strlen($matches[2]);
                            $actualNum = $startNum + ($displayP - 1);
                            $clone->warehouse_display = $prefix . sprintf("%0{$digits}d", $actualNum);
                        } else {
                            $clone->warehouse_display = $firstPallet . ($displayP > 1 ? ' - P' . $displayP : '');
                        }
                    }
                    $palletClones[] = $clone;
                }

                $this->reconcileLedgerPalletBalances($palletClones, $totalBalance);
                foreach ($palletClones as $clone) {
                    $expandedInbound->push($clone);
                }
            } else {
                if ($entry->pallet_start !== null && $entry->warehouse_id && $entry->row_name) {
                    $mapKey = $entry->warehouse_id . '-' . $entry->row_name;
                    $rowLetter = $rowLetterMap[$mapKey] ?? '';
                    if ($rowLetter) {
                        $whPrefix = \App\Models\Warehouse::getPrefix($entry->warehouse_id, $entry->warehouse_name, $entry->row_name);
                        $psPadded = str_pad((int)$entry->pallet_start, $rowDigitsMap[$mapKey] ?? 3, '0', STR_PAD_LEFT);
                        $entry->warehouse_display = "{$whPrefix}.{$rowLetter}{$psPadded}";
                    } else {
                        $parts = preg_split('/ to /i', $entry->row_name);
                        $firstPallet = trim($parts[0]);
                        if (preg_match('/^(.*?)(\d+)$/', $firstPallet, $matches)) {
                            $prefix = $matches[1];
                            $startNum = (int)$matches[2];
                            $digits = strlen($matches[2]);
                            $actualNum = $startNum + ((int)$entry->pallet_start - 1);
                            $entry->warehouse_display = $prefix . sprintf("%0{$digits}d", $actualNum);
                        } else {
                            $entry->warehouse_display = $firstPallet;
                        }
                    }
                }
                $expandedInbound->push($entry);
            }
        }

        return $expandedInbound;
    }

    /**
     * Parse an invoice filter input (array, comma-separated string, or single string) into clean trimmed values.
     */
    private function parseInvoiceFilter($input): array
    {
        if (empty($input)) {
            return [];
        }

        $cleanInvoices = [];
        foreach ((array) $input as $item) {
            if (is_string($item)) {
                foreach (explode(',', $item) as $part) {
                    $trimmed = trim($part);
                    if ($trimmed !== '') {
                        $cleanInvoices[] = $trimmed;
                    }
                }
            }
        }

        return array_values(array_unique($cleanInvoices));
    }

    public function outbound(Request $request)
    {
        $query = StockOut::with(['customer', 'warehouse', 'toWarehouse', 'transporter', 'items.product']);

        // Apply filters
        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->date_to);
        }

        if ($request->filled('customer_id')) {
            $query->where('customer_id', $request->customer_id);
        }

        if ($request->filled('warehouse_id')) {
            $query->where('warehouse_id', $request->warehouse_id);
        }

        $cleanInvoices = $this->parseInvoiceFilter($request->outbound_invoice ?? $request->invoice_no);
        if (!empty($cleanInvoices)) {
            $query->where(function($q) use ($cleanInvoices) {
                $q->whereIn('dispatched_invoice_no', $cleanInvoices)
                  ->orWhereIn('delivery_no', $cleanInvoices)
                  ->orWhereIn('gatepass_no', $cleanInvoices);
                foreach ($cleanInvoices as $inv) {
                    $q->orWhere('dispatched_invoice_no', 'like', '%' . $inv . '%')
                      ->orWhere('delivery_no', 'like', '%' . $inv . '%')
                      ->orWhere('gatepass_no', 'like', '%' . $inv . '%');
                }
            });
        }

        // Get paginated results
        $stockOuts = $query->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc')
            ->paginate(20);

        // Calculate summary statistics
        $baseQuery = StockOut::query();

        // Apply same filters for summary
        if ($request->filled('date_from')) {
            $baseQuery->whereDate('created_at', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $baseQuery->whereDate('created_at', '<=', $request->date_to);
        }
        if ($request->filled('customer_id')) {
            $baseQuery->where('customer_id', $request->customer_id);
        }
        if ($request->filled('warehouse_id')) {
            $baseQuery->where('warehouse_id', $request->warehouse_id);
        }
        if (!empty($cleanInvoices)) {
            $baseQuery->where(function($q) use ($cleanInvoices) {
                $q->whereIn('dispatched_invoice_no', $cleanInvoices)
                  ->orWhereIn('delivery_no', $cleanInvoices)
                  ->orWhereIn('gatepass_no', $cleanInvoices);
                foreach ($cleanInvoices as $inv) {
                    $q->orWhere('dispatched_invoice_no', 'like', '%' . $inv . '%')
                      ->orWhere('delivery_no', 'like', '%' . $inv . '%')
                      ->orWhere('gatepass_no', 'like', '%' . $inv . '%');
                }
            });
        }

        $summary = [
            'total_entries' => $baseQuery->count(),
            'total_quantity' => DB::table('stock_out_items')
                ->whereIn('stock_out_id', $baseQuery->pluck('id'))
                ->sum('dispatch_quantity'),
            'total_units' => DB::table('stock_out_items')
                ->whereIn('stock_out_id', $baseQuery->pluck('id'))
                ->sum('units_dispatch'),
        ];

        // Get filter options
        $customers = \App\Models\Customer::orderBy('name', 'asc')->get();
        $warehouses = \App\Models\Warehouse::orderBy('name', 'asc')->get();

        $outboundInvoicesList = DB::table('stock_outs')
            ->whereNotNull('dispatched_invoice_no')
            ->where('dispatched_invoice_no', '!=', '')
            ->pluck('dispatched_invoice_no')
            ->concat(
                DB::table('stock_outs')
                    ->whereNotNull('delivery_no')
                    ->where('delivery_no', '!=', '')
                    ->pluck('delivery_no')
            )
            ->concat(
                DB::table('stock_outs')
                    ->whereNotNull('gatepass_no')
                    ->where('gatepass_no', '!=', '')
                    ->pluck('gatepass_no')
            )
            ->unique()
            ->sort()
            ->values();

        return view('reports.outbound', compact('stockOuts', 'summary', 'customers', 'warehouses', 'outboundInvoicesList'));
    }

    public function inboundExport(Request $request)
    {
        $query = StockIn::with(['vendor', 'warehouse', 'transporter', 'arrivedFrom', 'items.product', 'items.warehouseRow'])
            ->where('source_type', 'inbound');

        // Apply same filters as inbound report
        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->date_to);
        }
        if ($request->filled('vendor_id')) {
            $query->where('vendor_id', $request->vendor_id);
        }
        if ($request->filled('warehouse_id')) {
            $query->where('warehouse_id', $request->warehouse_id);
        }
        if ($request->filled('inbound_invoice') || $request->filled('invoice_no')) {
            $rawInvoices = (array) ($request->inbound_invoice ?? $request->invoice_no);
            $cleanInvoices = [];
            foreach ($rawInvoices as $item) {
                if (is_string($item)) {
                    foreach (explode(',', $item) as $part) {
                        $trimmed = trim($part);
                        if ($trimmed !== '') {
                            $cleanInvoices[] = $trimmed;
                        }
                    }
                }
            }
            if (!empty($cleanInvoices)) {
                $query->where(function($q) use ($cleanInvoices) {
                    $q->whereIn('inbound_invoice_no', $cleanInvoices)
                      ->orWhereIn('dispatched_invoice_no', $cleanInvoices);
                    foreach ($cleanInvoices as $inv) {
                        $q->orWhere('inbound_invoice_no', 'like', '%' . $inv . '%')
                          ->orWhere('dispatched_invoice_no', 'like', '%' . $inv . '%');
                    }
                });
            }
        }
        if ($request->filled('qc_status')) {
            $query->whereHas('items', function($q) use ($request) {
                $q->where('quality_clearance', $request->qc_status);
            });
        }

        $stockIns = $query->orderBy('created_at', 'desc')->orderBy('id', 'desc')->get();

        // Build row-letter mapping and digits padding
        $rowLetterMap = \App\Models\WarehouseRow::getRowLetterMap();
        $rowDigitsMap = \App\Models\WarehouseRow::getRowDigitsMap();

        // Pre-compute pallet positions across ALL items (opening + inbound) so they match stock ledger
        $rowPalletOffsets = [];
        $inboundPositions = [];
        $allItems = \App\Models\StockInItem::whereHas('stockIn', fn($q) => $q->whereIn('source_type', ['opening', 'inbound']))
            ->whereNotNull('warehouse_row_id')
            ->with('stockIn', 'warehouseRow')
            ->orderBy('created_at')
            ->get();
        foreach ($allItems as $item) {
            $whId = $item->warehouse_id;
            $row = $item->warehouseRow;
            if (!$whId || !$row || !$row->row_name) continue;
            $palletCount = (int)$item->pallets_used;
            
            $maxPerPallet = $item->product->cartons_per_pallet ?? null;
            if ($maxPerPallet > 0 && $item->units_received > 0) {
                $requiredPallets = ceil((float)$item->units_received / $maxPerPallet);
                if ($requiredPallets > $palletCount) {
                    if ($item->pallet_start !== null) {
                        $currentEnd = (int)$item->pallet_start + $palletCount - 1;
                        $item->pallet_start = max(1, $currentEnd - $requiredPallets + 1);
                    }
                    $palletCount = $requiredPallets;
                }
            }

            $rowKey = $whId . '-' . $row->row_name;
            if (!isset($rowPalletOffsets[$rowKey])) $rowPalletOffsets[$rowKey] = 0;
            
            if ($item->pallet_start !== null) {
                $palletStart = (int)$item->pallet_start;
                $palletEnd = $palletStart + $palletCount - 1;
                $rowPalletOffsets[$rowKey] = max($rowPalletOffsets[$rowKey], $palletEnd);
            } else {
                $palletStart = $rowPalletOffsets[$rowKey] + 1;
                $palletEnd = $rowPalletOffsets[$rowKey] + $palletCount;
                $rowPalletOffsets[$rowKey] = $palletEnd;
            }
            if ($item->stockIn->source_type === 'inbound') {
                $rw = $rowLetterMap[$rowKey] ?? '';
                $wp = substr(\App\Models\Warehouse::getPrefix($whId, $item->warehouse?->name, $item->warehouseRow?->row_name), 1);
                $inboundPositions[$item->id] = [
                    'start' => $palletStart, 'end' => $palletEnd,
                    'letter' => $rw, 'wh_padded' => $wp,
                    'row_key' => $rowKey,
                ];
            }
        }

        // Generate CSV
        $filename = 'inbound_report_' . date('Y-m-d_His') . '.csv';
        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
        ];

        $callback = function() use ($stockIns, $inboundPositions, $rowDigitsMap) {
            $file = fopen('php://output', 'w');
            
            // Header row
            fputcsv($file, [
                'Date', 'Item Code', 'Product Name', 'Warehouse', 'Category', 'UOM',
                'IBD', 'PO', 'Vendor Batch', 'SAP Batch', 'Packing', 'Pack Size',
                'Units Received', 'Total Qty', 'MFG Date', 'Expiry Date',
                'Days in Warehouse', 'Balance Qty', 'Pallets Used', 'Quality Check',
                'Sound', 'Blocked', 'Hold',
                'Entry ID', 'Source Type', 'Vendor', 'Arrived From', 'Transporter',
                'Inbound Invoice', 'Dispatched Invoice', 'Shipment No', 'STO No',
                'Delivery No', 'Vehicle No', 'Vehicle Size', 'Driver Name', 'Driver Mobile',
                'Vehicle In Time', 'Vehicle Out Time', 'Picker', 'Shipment Type',
                'Warehouse Row', 'Item Remarks', 'General Remarks'
            ]);

            // Pre-compute days in warehouse for each stockIn
            $daysInWh = [];
            foreach ($stockIns as $stockIn) {
                $daysInWh[$stockIn->id] = $stockIn->created_at
                    ? now()->startOfDay()->diffInDays($stockIn->created_at->startOfDay())
                    : '';
            }

            // Data rows
            foreach ($stockIns as $stockIn) {
                foreach ($stockIn->items as $item) {
                    if ($request->filled('qc_status') && $item->quality_clearance !== $request->qc_status) {
                        continue;
                    }
                    $warehouseDisplay = $item->warehouse->name ?? ($stockIn->warehouse->name ?? '');
                    $unitsVal = $item->units_received ?? 0;
                    $qtyVal = $item->total_quantity ?? 0;
                    $balVal = $item->balance_quantity ?? 0;
                    $palletsVal = $item->pallets_used ?? 0;
                    $rowNameVal = $item->warehouseRow?->row_name ?? '';

                    $pos = $inboundPositions[$item->id] ?? null;

                    if ($pos) {
                        $whPadded = $pos['wh_padded'];
                        $rowLetter = $pos['letter'];
                        $palletStart = $pos['start'];
                        $palletEnd = $pos['end'];
                        $numPallets = $palletEnd - $palletStart + 1;

                        $maxPerPallet = $item->product->cartons_per_pallet ?? null;
                        $totalUnits = (float) $unitsVal;
                        $totalQty = (float) $qtyVal;
                        $totalBalance = (float) $balVal;
                        $remainingUnits = $totalUnits;
                        $assignedQty = 0.0;
                        $assignedBalance = 0.0;

                        for ($p = $palletStart; $p <= $palletEnd; $p++) {
                            $isLast = ($p == $palletEnd);
                            if ($maxPerPallet) {
                                $perPalletUnits = min($maxPerPallet, $remainingUnits);
                            } else {
                                $perPalletUnits = $numPallets > 0 ? $totalUnits / $numPallets : $totalUnits;
                            }
                            $ratio = $totalUnits > 0 ? $perPalletUnits / $totalUnits : 0;
                            $palletQty = $isLast ? $totalQty - $assignedQty : round($ratio * $totalQty, 4);
                            $palletBalance = $isLast ? $totalBalance - $assignedBalance : round($ratio * $totalBalance, 4);
                            $remainingUnits -= $perPalletUnits;
                            $assignedQty += $palletQty;
                            $assignedBalance += $palletBalance;

                            $psPadded = str_pad($p, $rowDigitsMap[$pos['row_key']] ?? 3, '0', STR_PAD_LEFT);
                            $rowNameStr = $item->warehouseRow->row_name ?? '';
                            $wName = (strpos($rowNameStr, '.') !== false) ? explode('.', $rowNameStr)[0] : "W{$whPadded}";
                            $warehouseDisplay = "{$wName}.{$rowLetter}{$psPadded}";

                            fputcsv($file, [
                                $stockIn->created_at?->format('d.m.Y h:i A') ?? '',
                                $item->product?->item_code ?? '',
                                $item->product?->name ?? '',
                                $warehouseDisplay,
                                $item->product?->category?->name ?? '',
                                $item->product?->uom?->name ?? ($item->uom_snapshot ?? ''),
                                $stockIn->ibd_no ?? $item->ibd_no ?? '',
                                $stockIn->po_no ?? $item->po_no ?? '',
                                $item->vendor_batch ?? '',
                                $item->sap_batch ?? '',
                                $item->product?->packingType?->name ?? ($item->packing_snapshot ?? ''),
                                $item->pack_size_snapshot ?? '',
                                $perPalletUnits,
                                $palletQty,
                                $item->mfg_date ?? '',
                                $item->expiry_date ?? '',
                                $daysInWh[$stockIn->id] ?? '',
                                $palletBalance,
                                1,
                                $item->quality_clearance ?? '',
                                $item->sound_stock ? 'Yes' : 'No',
                                $item->block_stock ? 'Yes' : 'No',
                                $item->hold_stock ? 'Yes' : 'No',
                                $stockIn->id,
                    $stockIn->source_type ?? '',
                    $stockIn->vendor->name ?? '',
                    $stockIn->arrivedFrom->name ?? '',
                    $stockIn->transporter->name ?? '',
                    $stockIn->inbound_invoice_no ?? '',
                    $stockIn->dispatched_invoice_no ?? '',
                    $stockIn->shipment_no ?? '',
                    $stockIn->sto_no ?? '',
                    $stockIn->delivery_no ?? '',
                    $stockIn->vehicle_no ?? '',
                                $stockIn->vehicle_size ?? '',
                                $stockIn->driver_name ?? '',
                                $stockIn->driver_mobile ?? '',
                                $stockIn->vehicle_in_time ?? '',
                                $stockIn->vehicle_out_time ?? '',
                                $stockIn->picker ?? '',
                                $stockIn->shipment_type ?? '',
                                $rowNameVal,
                                $item->remarks ?? '',
                                $stockIn->remarks ?? ''
                            ]);
                        }
                    } else {
                        fputcsv($file, [
                            $stockIn->created_at?->format('d.m.Y h:i A') ?? '',
                            $item->product?->item_code ?? '',
                            $item->product?->name ?? '',
                            $warehouseDisplay,
                            $item->product?->category?->name ?? '',
                            $item->product?->uom?->name ?? ($item->uom_snapshot ?? ''),
                            $stockIn->ibd_no ?? $item->ibd_no ?? '',
                            $stockIn->po_no ?? $item->po_no ?? '',
                            $item->vendor_batch ?? '',
                            $item->sap_batch ?? '',
                            $item->product?->packingType?->name ?? ($item->packing_snapshot ?? ''),
                            $item->pack_size_snapshot ?? '',
                            $unitsVal,
                            $qtyVal,
                            $item->mfg_date ?? '',
                            $item->expiry_date ?? '',
                            $daysInWh[$stockIn->id] ?? '',
                            $balVal,
                            $palletsVal,
                            $item->quality_clearance ?? '',
                            $item->sound_stock ? 'Yes' : 'No',
                            $item->block_stock ? 'Yes' : 'No',
$item->hold_stock ? 'Yes' : 'No',
                                $stockIn->id,
                                $stockIn->source_type ?? '',
                                $stockIn->vendor->name ?? '',
                                $stockIn->arrivedFrom->name ?? '',
                                $stockIn->transporter->name ?? '',
                                $stockIn->inbound_invoice_no ?? '',
                                $stockIn->dispatched_invoice_no ?? '',
                                $stockIn->shipment_no ?? '',
                                $stockIn->sto_no ?? '',
                                $stockIn->delivery_no ?? '',
                                $stockIn->vehicle_no ?? '',
                            $stockIn->vehicle_size ?? '',
                            $stockIn->driver_name ?? '',
                            $stockIn->driver_mobile ?? '',
                            $stockIn->vehicle_in_time ?? '',
                            $stockIn->vehicle_out_time ?? '',
                            $stockIn->picker ?? '',
                            $stockIn->shipment_type ?? '',
                            $rowNameVal,
                            $item->remarks ?? '',
                            $stockIn->remarks ?? ''
                        ]);
                    }
                }
            }

            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    /**
     * Export Outbound Report to Excel
     */
    public function outboundExport(Request $request)
    {
        $query = StockOut::with(['customer', 'warehouse', 'toWarehouse', 'transporter', 'items.product', 'items.warehouseRow']);

        // Apply same filters as outbound report
        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->date_to);
        }
        if ($request->filled('customer_id')) {
            $query->where('customer_id', $request->customer_id);
        }
        if ($request->filled('warehouse_id')) {
            $query->where('warehouse_id', $request->warehouse_id);
        }
        $cleanInvoices = $this->parseInvoiceFilter($request->outbound_invoice ?? $request->invoice_no);
        if (!empty($cleanInvoices)) {
            $query->where(function($q) use ($cleanInvoices) {
                $q->whereIn('dispatched_invoice_no', $cleanInvoices)
                  ->orWhereIn('delivery_no', $cleanInvoices)
                  ->orWhereIn('gatepass_no', $cleanInvoices);
                foreach ($cleanInvoices as $inv) {
                    $q->orWhere('dispatched_invoice_no', 'like', '%' . $inv . '%')
                      ->orWhere('delivery_no', 'like', '%' . $inv . '%')
                      ->orWhere('gatepass_no', 'like', '%' . $inv . '%');
                }
            });
        }

        $stockOuts = $query->orderBy('created_at', 'desc')->get();

        // Build row-letter mapping and digits padding
        $rowLetterMap = \App\Models\WarehouseRow::getRowLetterMap();
        $rowDigitsMap = \App\Models\WarehouseRow::getRowDigitsMap();

        // Pre-compute pallet positions across ALL outbound items for consistency
        $rowPalletOffsets = [];
        $outboundPositions = [];
        $allOutItems = \App\Models\StockOutItem::where('pallets_returned', '>', 0)
            ->whereNotNull('warehouse_row_id')
            ->with('warehouse', 'warehouseRow')
            ->orderBy('created_at')
            ->get();
        foreach ($allOutItems as $item) {
            $whId = $item->warehouse_id;
            $row = $item->warehouseRow;
            if (!$whId || !$row || !$row->row_name) continue;
            
            $rowKey = $whId . '-' . $row->row_name;
            $rw = $rowLetterMap[$rowKey] ?? '';
            $wp = substr(\App\Models\Warehouse::getPrefix($whId, $item->warehouse?->name, $row->row_name ?? null), 1);
            
            $palletStart = $item->pallet_position !== null ? (int)$item->pallet_position : 1;
            $palletCount = (int)$item->pallets_returned;
            $palletEnd = $item->pallet_position !== null ? $palletStart + $palletCount - 1 : $palletStart;
            
            $outboundPositions[$item->id] = [
                'start' => $palletStart, 'end' => $palletEnd,
                'letter' => $rw, 'wh_padded' => $wp,
                'row_key' => $rowKey,
            ];
        }

        // Generate CSV
        $filename = 'outbound_report_' . date('Y-m-d_His') . '.csv';
        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
        ];

        $callback = function() use ($stockOuts, $outboundPositions, $rowDigitsMap) {
            $file = fopen('php://output', 'w');
            
            // Header row
            fputcsv($file, [
                'Date', 'Item Code', 'Product Name', 'Warehouse', 'Category', 'UOM',
                'IBD', 'PO', 'Vendor Batch', 'SAP Batch', 'Packing', 'Pack Size',
                'Units Dispatch', 'Dispatch Qty', 'MFG Date', 'Expiry Date',
                'Balance Qty', 'Pallets Used', 'Quality Check', 'Sound', 'Blocked', 'Hold',
                'Entry ID', 'Source Type', 'To Warehouse', 'Customer', 'Transporter',
                'Dispatched Invoice', 'Delivery No', 'Gatepass No', 'STO No', 'Shipment No',
                'Vehicle No', 'Vehicle Size', 'Driver Name', 'Driver Mobile',
                'Vehicle In Time', 'Vehicle Out Time', 'Picker',
                'Warehouse Row', 'Item Remarks', 'General Remarks'
            ]);

            // Data rows
            foreach ($stockOuts as $stockOut) {
                foreach ($stockOut->items as $item) {
                    $warehouseDisplay = $stockOut->warehouse->name ?? '';
                    $unitsVal = $item->units_dispatch ?? 0;
                    $qtyVal = $item->dispatch_quantity ?? 0;
                    $palletsVal = $item->pallets_returned ?? 0;
                    $rowNameVal = $item->warehouseRow?->row_name ?? '';

                    $pos = $outboundPositions[$item->id] ?? null;

                    if ($pos) {
                        $whPadded = $pos['wh_padded'];
                        $rowLetter = $pos['letter'];
                        $palletStart = $pos['start'];
                        $palletEnd = $pos['end'];
                        $numPallets = $palletEnd - $palletStart + 1;

                        $maxPerPallet = $item->product->cartons_per_pallet ?? null;
                        $totalUnits = (float) $unitsVal;
                        $totalQty = (float) $qtyVal;
                        $remainingUnits = $totalUnits;
                        $assignedQty = 0.0;

                        for ($p = $palletStart; $p <= $palletEnd; $p++) {
                            $isLast = ($p == $palletEnd);
                            if ($maxPerPallet) {
                                $perPalletUnits = min($maxPerPallet, $remainingUnits);
                            } else {
                                $perPalletUnits = $numPallets > 0 ? $totalUnits / $numPallets : $totalUnits;
                            }
                            $ratio = $totalUnits > 0 ? $perPalletUnits / $totalUnits : 0;
                            $palletQty = $isLast ? $totalQty - $assignedQty : round($ratio * $totalQty, 4);
                            $remainingUnits -= $perPalletUnits;
                            $assignedQty += $palletQty;

                            $psPadded = str_pad($p, $rowDigitsMap[$pos['row_key']] ?? 3, '0', STR_PAD_LEFT);
                            $rowNameStr = $item->warehouseRow->row_name ?? '';
                            $wName = (strpos($rowNameStr, '.') !== false) ? explode('.', $rowNameStr)[0] : "W{$whPadded}";
                            $warehouseDisplay = "{$wName}.{$rowLetter}{$psPadded}";

                            fputcsv($file, [
                                $stockOut->created_at?->format('d.m.Y h:i A') ?? '',
                                $item->product?->item_code ?? '',
                                $item->product?->name ?? '',
                                $warehouseDisplay,
                                $item->product?->category?->name ?? '',
                                $item->product?->uom?->name ?? '',
                                $stockOut->ibd_no ?? $item->ibd_no ?? '',
                                $stockOut->po_no ?? $item->po_no ?? '',
                                $item->vendor_batch ?? '',
                                $item->sap_batch ?? '',
                                $item->product?->packingType?->name ?? '',
                                $item->pack_size_snapshot ?? '',
                                $perPalletUnits,
                                $palletQty,
                                $item->mfg_date ?? '',
                                $item->expiry_date ?? '',
                                '', // Balance Qty N/A
                                1,
                                '', // Quality Check N/A
                                '', // Sound N/A
                                '', // Blocked N/A
                                '', // Hold N/A,
                                $stockOut->id,
                                $stockOut->source_type ?? '',
                                $stockOut->toWarehouse->name ?? '',
                                $stockOut->customer->name ?? 'Transfer',
                                $stockOut->transporter->name ?? '',
                                $stockOut->dispatched_invoice_no ?? '',
                                $stockOut->delivery_no ?? '',
                                $stockOut->gatepass_no ?? '',
                                $stockOut->sto_no ?? '',
                                $stockOut->shipment_no ?? '',
                                $stockOut->vehicle_no ?? '',
                                $stockOut->vehicle_size ?? '',
                                $stockOut->driver_name ?? '',
                                $stockOut->driver_mobile ?? '',
                                $stockOut->vehicle_in_time ?? '',
                                $stockOut->vehicle_out_time ?? '',
                                $stockOut->picker ?? '',
                                $rowNameVal,
                                $item->remarks ?? '',
                                $stockOut->remarks ?? ''
                            ]);
                        }
                    } else {
                        fputcsv($file, [
                            $stockOut->created_at?->format('d.m.Y h:i A') ?? '',
                            $item->product?->item_code ?? '',
                            $item->product?->name ?? '',
                            $warehouseDisplay,
                            $item->product?->category?->name ?? '',
                            $item->product?->uom?->name ?? '',
                            $stockOut->ibd_no ?? $item->ibd_no ?? '',
                            $stockOut->po_no ?? $item->po_no ?? '',
                            $item->vendor_batch ?? '',
                            $item->sap_batch ?? '',
                            $item->product?->packingType?->name ?? '',
                            $item->pack_size_snapshot ?? '',
                            $unitsVal,
                            $qtyVal,
                            $item->mfg_date ?? '',
                            $item->expiry_date ?? '',
                            '', // Balance Qty N/A
                            $palletsVal,
                            '', // Quality Check N/A
                            '', // Sound N/A
                            '', // Blocked N/A
                            '', // Hold N/A,
                                $stockOut->id,
                                $stockOut->source_type ?? '',
                                $stockOut->toWarehouse->name ?? '',
                                $stockOut->customer->name ?? 'Transfer',
                                $stockOut->transporter->name ?? '',
                                $stockOut->dispatched_invoice_no ?? '',
                                $stockOut->delivery_no ?? '',
                                $stockOut->gatepass_no ?? '',
                                $stockOut->sto_no ?? '',
                                $stockOut->shipment_no ?? '',
                                $stockOut->vehicle_no ?? '',
                                $stockOut->vehicle_size ?? '',
                                $stockOut->driver_name ?? '',
                                $stockOut->driver_mobile ?? '',
                                $stockOut->vehicle_in_time ?? '',
                                $stockOut->vehicle_out_time ?? '',
                                $stockOut->picker ?? '',
                                $rowNameVal,
                                $item->remarks ?? '',
                                $stockOut->remarks ?? ''
                            ]);
                    }
                }
            }

            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    /**
     * Generate PDF for a StockIn (inbound) entry.
     */
    public function inboundPdf($stockInId)
    {
        $stockIn = \App\Models\StockIn::with([
            'vendor', 
            'warehouse', 
            'transporter', 
            'arrivedFrom',
            'items.product',
            'items.warehouseRow'
        ])->findOrFail($stockInId);

        // If PDF package available, return PDF download, otherwise return HTML view
        if (class_exists('\\Barryvdh\\DomPDF\\Facade\\Pdf') || class_exists('PDF')) {
            try {
                $pdf = \PDF::loadView('reports.pdf.inbound', compact('stockIn'));
                $pdf->setPaper('a4', 'portrait');
                return $pdf->download('inbound_' . $stockInId . '_' . date('Ymd') . '.pdf');
            } catch (\Throwable $e) {
                \Log::error('PDF generation failed for inbound ' . $stockInId . ': ' . $e->getMessage());
                return view('reports.pdf.inbound', compact('stockIn'));
            }
        }

        return view('reports.pdf.inbound', compact('stockIn'));
    }

    /**
     * Generate PDF for a StockOut (outbound) entry.
     */
    public function outboundPdf($stockOutId)
    {
        $stockOut = \App\Models\StockOut::with([
            'customer', 
            'warehouse', 
            'toWarehouse',
            'transporter', 
            'items.product',
            'items.warehouseRow'
        ])->findOrFail($stockOutId);

        if (class_exists('\\Barryvdh\\DomPDF\\Facade\\Pdf') || class_exists('PDF')) {
            try {
                $pdf = \PDF::loadView('reports.pdf.outbound', compact('stockOut'));
                $pdf->setPaper('a4', 'portrait');
                return $pdf->download('outbound_' . $stockOutId . '_' . date('Ymd') . '.pdf');
            } catch (\Throwable $e) {
                \Log::error('PDF generation failed for outbound ' . $stockOutId . ': ' . $e->getMessage());
                return view('reports.pdf.outbound', compact('stockOut'));
            }
        }

        return view('reports.pdf.outbound', compact('stockOut'));
    }

    /**
     * Get invoice suggestions for inbound search
     */
    public function inboundInvoiceSuggestions(Request $request)
    {
        $search = $request->get('q', '');

        if (strlen($search) < 2) {
            return response()->json([]);
        }

        $suggestions = StockIn::where('source_type', 'inbound')
            ->where(function($q) use ($search) {
                $q->where('inbound_invoice_no', 'like', '%' . $search . '%')
                  ->orWhere('dispatched_invoice_no', 'like', '%' . $search . '%');
            })
            ->where(function($q) {
                $q->whereNotNull('dispatched_invoice_no')
                  ->orWhereNotNull('inbound_invoice_no');
            })
            ->select('id', 'inbound_invoice_no', 'dispatched_invoice_no', 'created_at', 'vendor_id')
            ->with('vendor:id,name')
            ->latest()
            ->limit(10)
            ->get()
            ->filter(function($stockIn) {
                return $stockIn->dispatched_invoice_no || $stockIn->inbound_invoice_no;
            })
            ->map(function($stockIn) {
                $invoice = $stockIn->dispatched_invoice_no ?? $stockIn->inbound_invoice_no;
                return [
                    'id' => $stockIn->id,
                    'invoice' => $invoice,
                    'vendor' => $stockIn->vendor->name ?? 'N/A',
                    'date' => $stockIn->created_at->format('d.m.Y'),
                    'label' => $invoice . ' - ' . ($stockIn->vendor->name ?? 'N/A') . ' (' . $stockIn->created_at->format('d.m.Y') . ')'
                ];
            })
            ->values();

        return response()->json($suggestions);
    }

    /**
     * Get invoice suggestions for outbound search
     */
    public function outboundInvoiceSuggestions(Request $request)
    {
        $search = $request->get('q', '');

        if (strlen($search) < 2) {
            return response()->json([]);
        }

        $suggestions = StockOut::where(function($q) use ($search) {
                $q->where('dispatched_invoice_no', 'like', '%' . $search . '%')
                  ->orWhere('delivery_no', 'like', '%' . $search . '%')
                  ->orWhere('gatepass_no', 'like', '%' . $search . '%');
            })
            ->where(function($q) {
                $q->whereNotNull('dispatched_invoice_no')
                  ->orWhereNotNull('delivery_no')
                  ->orWhereNotNull('gatepass_no');
            })
            ->select('id', 'dispatched_invoice_no', 'delivery_no', 'gatepass_no', 'created_at', 'customer_id')
            ->with('customer:id,name')
            ->latest()
            ->limit(10)
            ->get()
            ->filter(function($stockOut) {
                return $stockOut->dispatched_invoice_no || $stockOut->delivery_no || $stockOut->gatepass_no;
            })
            ->map(function($stockOut) {
                $invoice = $stockOut->dispatched_invoice_no ?? $stockOut->delivery_no ?? $stockOut->gatepass_no;
                return [
                    'id' => $stockOut->id,
                    'invoice' => $invoice,
                    'customer' => $stockOut->customer->name ?? 'Transfer',
                    'date' => $stockOut->created_at->format('d.m.Y'),
                    'label' => $invoice . ' - ' . ($stockOut->customer->name ?? 'Transfer') . ' (' . $stockOut->created_at->format('d.m.Y') . ')'
                ];
            })
            ->values();

        return response()->json($suggestions);
    }

    /**
     * Warehouse Stock Report
     */
    public function warehouseStock(Request $request)
    {
        $warehouses = \App\Models\Warehouse::orderBy('name')->get();
        $products = \App\Models\Product::orderBy('name')->get();

        // Build query for detailed stock data with location, pallets, and batch info
        $query = DB::table('stock_in_items')
            ->join('stock_ins', 'stock_in_items.stock_in_id', '=', 'stock_ins.id')
            ->join('products', 'stock_in_items.product_id', '=', 'products.id')
            ->join('warehouses', 'stock_in_items.warehouse_id', '=', 'warehouses.id')
            ->leftJoin('warehouse_rows', 'stock_in_items.warehouse_row_id', '=', 'warehouse_rows.id')
            ->select(
                'stock_in_items.id as stock_in_item_id',
                'products.id as product_id',
                'products.item_code',
                'products.name as product_name',
                'warehouses.id as warehouse_id',
                'warehouses.name as warehouse_name',
                'warehouse_rows.id as row_id',
                'warehouse_rows.row_name',
                'stock_in_items.sap_batch',
                'stock_in_items.vendor_batch',
                'stock_in_items.expiry_date',
                'stock_in_items.mfg_date',
                'stock_in_items.pack_size_snapshot',
                'stock_in_items.units_received',
                'stock_in_items.pallets_used',
                'stock_in_items.pallet_start',
                'stock_in_items.total_quantity',
                'stock_in_items.balance_quantity',
                'stock_in_items.quality_clearance',
                'products.cartons_per_pallet'
            )
            ->where('stock_in_items.balance_quantity', '>', 0);

        if ($activeGroupId = \App\Support\ActiveStockGroup::id()) {
            $query->where('products.product_group_id', $activeGroupId);
        }

        // Apply warehouse filter
        if ($request->filled('warehouse_id')) {
            $query->where('warehouses.id', $request->warehouse_id);
        }

        // Apply product filter
        if ($request->filled('product_id')) {
            $query->where('products.id', $request->product_id);
        }

        // Apply search filter (item code, product name, batches, location)
        if ($request->filled('search')) {
            $search = trim($request->search);
            $query->where(function ($q) use ($search) {
                $q->where('products.item_code', 'like', '%' . $search . '%')
                  ->orWhere('products.name', 'like', '%' . $search . '%')
                  ->orWhere('stock_in_items.sap_batch', 'like', '%' . $search . '%')
                  ->orWhere('stock_in_items.vendor_batch', 'like', '%' . $search . '%')
                  ->orWhere('warehouse_rows.row_name', 'like', '%' . $search . '%');
            });
        }

        // Apply date range filter
        if ($request->filled('date_from')) {
            $query->whereDate('stock_in_items.created_at', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->whereDate('stock_in_items.created_at', '<=', $request->date_to);
        }

        $stockReport = $query->orderBy('warehouses.name')
            ->orderBy('products.name')
            ->orderBy('warehouse_rows.row_name')
            ->orderBy('stock_in_items.sap_batch')
            ->get();

        // Build row-letter mapping and digits padding
        $rowLetterMap = \App\Models\WarehouseRow::getRowLetterMap();
        $rowDigitsMap = \App\Models\WarehouseRow::getRowDigitsMap();

        $rowPalletOffsets = [];
        $expanded = collect();
        foreach ($stockReport as $entry) {
            if ($entry->warehouse_id && $entry->row_name && ($entry->pallets_used ?? 0) > 0) {
                $rowKey = $entry->warehouse_id . '-' . $entry->row_name;
                if (!isset($rowPalletOffsets[$rowKey])) $rowPalletOffsets[$rowKey] = 0;
                $maxPerPallet = $entry->cartons_per_pallet ?? null;
                if ($maxPerPallet > 0 && $entry->units_received > 0) {
                    $requiredPallets = ceil((float)$entry->units_received / $maxPerPallet);
                }

                $palletStart = $entry->pallet_start ?? ($rowPalletOffsets[$rowKey] + 1);
                $palletEnd = $palletStart + ($entry->pallets_used ?? 1) - 1;
                $rowPalletOffsets[$rowKey] = max($rowPalletOffsets[$rowKey], $palletEnd);
                
                $mapKey = $entry->warehouse_id . '-' . $entry->row_name;
                $rowLetter = $rowLetterMap[$mapKey] ?? '';
                $whPrefix = \App\Models\Warehouse::getPrefix($entry->warehouse_id, $entry->warehouse_name, $entry->row_name);

                $totalUnits = (float) $entry->units_received;
                $totalQty = (float) $entry->total_quantity;
                $totalBalance = (float) $entry->balance_quantity;
                $remainingUnits = $totalUnits;
                $assignedQty = 0.0;
                $assignedBalance = 0.0;
                $numPallets = $palletEnd - $palletStart + 1;

                $itemDispatches = DB::table('stock_out_items')
                    ->where('stock_in_item_id', $entry->stock_in_item_id)
                    ->select('pallet_position', DB::raw('SUM(dispatch_quantity) as qty_out'))
                    ->groupBy('pallet_position')
                    ->get();

                $transferOutTotal = (float) DB::table('stock_transfers')
                    ->where('stock_in_item_id', $entry->stock_in_item_id)
                    ->sum('quantity');

                $palletClones = [];
                $palletCapacity = $entry->row_id ? (\App\Models\WarehouseRow::find($entry->row_id)->pallet_capacity ?? 0) : 0;

                for ($p = $palletStart; $p <= $palletEnd; $p++) {
                    $clone = clone $entry;
                    $clone->pallets_used = 1;
                    $isLast = ($p == $palletEnd);
                    
                    if ($maxPerPallet) {
                        $perPalletUnits = min($maxPerPallet, $remainingUnits);
                    } else {
                        $perPalletUnits = $numPallets > 0 ? $totalUnits / $numPallets : $totalUnits;
                    }
                    $ratio = $totalUnits > 0 ? $perPalletUnits / $totalUnits : 0;
                    
                    $originalQty = $isLast ? $totalQty - $assignedQty : round($ratio * $totalQty, 4);

                    $palletDispatch = $itemDispatches->firstWhere('pallet_position', $p);
                    $qtyOut = $palletDispatch ? (float) $palletDispatch->qty_out : 0;

                    if ($transferOutTotal > 0) {
                        $canTake = min(max(0, $originalQty - $qtyOut), $transferOutTotal);
                        $qtyOut += $canTake;
                        $transferOutTotal -= $canTake;
                    }

                    $clone->units_received = $perPalletUnits;
                    $clone->total_quantity = $originalQty;
                    $clone->balance_quantity = max(0, $originalQty - $qtyOut);
                    
                    $remainingUnits -= $perPalletUnits;
                    $assignedQty += $clone->total_quantity;
                    $assignedBalance += $clone->balance_quantity;

                    $displayP = ($palletCapacity > 0 && $p > $palletCapacity) ? $palletCapacity : $p;
                    $psPadded = str_pad($displayP, $rowDigitsMap[$mapKey] ?? 3, '0', STR_PAD_LEFT);
                    $clone->warehouse_display = "{$whPrefix}.{$rowLetter}{$psPadded}";
                    $palletClones[] = $clone;
                }

                // Reconcile per-pallet balances with actual stock_in_items.balance_quantity
                $this->reconcileLedgerPalletBalances($palletClones, $totalBalance);
                foreach ($palletClones as $clone) {
                    if ($clone->balance_quantity > 0) {
                        $expanded->push($clone);
                    }
                }
            } else {
                $entry->warehouse_display = !empty($entry->row_name) ? $entry->row_name : null;
                $expanded->push($entry);
            }
        }
        $stockReport = $expanded;

        // Calculate summary
        $summary = [
            'total_products' => $stockReport->unique('product_id')->count(),
            'total_warehouses' => $stockReport->unique('warehouse_id')->count(),
            'total_pallets' => $stockReport->count(),
            'total_balance' => $stockReport->sum('balance_quantity'),
        ];

        return view('reports.warehouse_stock', compact('stockReport', 'warehouses', 'products', 'summary'));
    }

    /**
     * Build batch-wise stock summary rows (Product + Warehouse + PO + Vendor Batch + MFG + Expiry).
     * Shared by All Stocks report (screen) and its Excel export.
     */
    private function buildBatchWiseStockReport(Request $request)
    {
        // Products matching product/category/search filters
        $productQuery = \App\Models\Product::with(['category', 'uom', 'packingType']);
        if ($request->filled('product_id')) {
            $productQuery->where('id', $request->product_id);
        }
        if ($request->filled('category_id')) {
            $productQuery->where('product_category_id', $request->category_id);
        }
        if ($request->filled('search')) {
            $search = $request->search;
            $productQuery->where(function ($q) use ($search) {
                $q->where('item_code', 'like', '%' . $search . '%')
                  ->orWhere('name', 'like', '%' . $search . '%')
                  ->orWhereIn('id', DB::table('stock_in_items')
                      ->where('vendor_batch', 'like', '%' . $search . '%')
                      ->orWhere('sap_batch', 'like', '%' . $search . '%')
                      ->orWhere('po_no', 'like', '%' . $search . '%')
                      ->select('product_id'));
            });
        }
        $productsById = $productQuery->get()->keyBy('id');

        if ($productsById->isEmpty()) {
            return collect();
        }

        // Outbound per stock_in_item (respecting date filter)
        $outSub = DB::table('stock_out_items')
            ->whereNotNull('stock_in_item_id')
            ->select(
                'stock_in_item_id',
                DB::raw('SUM(dispatch_quantity) as qty_out'),
                DB::raw('SUM(units_dispatch) as units_out')
            )
            ->groupBy('stock_in_item_id');
        if ($request->filled('date_from')) {
            $outSub->whereDate('created_at', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $outSub->whereDate('created_at', '<=', $request->date_to);
        }

        $itemsQuery = DB::table('stock_in_items')
            ->join('stock_ins', 'stock_in_items.stock_in_id', '=', 'stock_ins.id')
            ->leftJoin('warehouses', 'stock_in_items.warehouse_id', '=', 'warehouses.id')
            ->leftJoinSub($outSub, 'so', 'so.stock_in_item_id', '=', 'stock_in_items.id')
            ->whereIn('stock_in_items.product_id', $productsById->keys())
            ->select(
                'stock_in_items.id',
                'stock_in_items.product_id',
                'stock_in_items.warehouse_id',
                'warehouses.name as warehouse_name',
                'stock_in_items.vendor_batch',
                'stock_in_items.sap_batch',
                DB::raw("COALESCE(NULLIF(stock_in_items.po_no, ''), stock_ins.po_no) as po_no"),
                'stock_in_items.mfg_date',
                'stock_in_items.expiry_date',
                'stock_in_items.total_quantity',
                'stock_in_items.balance_quantity',
                'stock_in_items.units_received',
                'stock_in_items.pack_size_snapshot',
                'stock_in_items.created_at',
                'stock_ins.source_type',
                DB::raw('COALESCE(so.qty_out, 0) as qty_out'),
                DB::raw('COALESCE(so.units_out, 0) as units_out')
            );

        if ($request->filled('warehouse_id')) {
            $itemsQuery->where('stock_in_items.warehouse_id', $request->warehouse_id);
        }

        $items = $itemsQuery->get();

        $dateFrom = $request->filled('date_from') ? \Carbon\Carbon::parse($request->date_from)->startOfDay() : null;
        $dateTo = $request->filled('date_to') ? \Carbon\Carbon::parse($request->date_to)->endOfDay() : null;

        $groups = [];
        foreach ($items as $it) {
            $key = implode('|', [
                $it->product_id,
                $it->warehouse_id,
                trim((string) $it->po_no),
                trim((string) $it->vendor_batch),
                (string) $it->mfg_date,
                (string) $it->expiry_date,
            ]);

            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'product_id' => $it->product_id,
                    'warehouse_id' => $it->warehouse_id,
                    'warehouse_name' => $it->warehouse_name ?? '-',
                    'po_no' => $it->po_no,
                    'vendor_batch' => $it->vendor_batch,
                    'sap_batches' => [],
                    'mfg_date' => $it->mfg_date,
                    'expiry_date' => $it->expiry_date,
                    'opening_stock' => 0.0,
                    'opening_units' => 0.0,
                    'inbound_stock' => 0.0,
                    'inbound_units_total' => 0.0,
                    'outbound_stock' => 0.0,
                    'outbound_units' => 0.0,
                    'balance_stock' => 0.0,
                    'first_inbound_date' => null,
                ];
            }
            $g = &$groups[$key];

            if (!empty($it->sap_batch)) {
                $g['sap_batches'][$it->sap_batch] = true;
            }

            $createdAt = $it->created_at ? \Carbon\Carbon::parse($it->created_at) : null;
            $inRange = (!$dateFrom || ($createdAt && $createdAt->gte($dateFrom)))
                    && (!$dateTo || ($createdAt && $createdAt->lte($dateTo)));

            $itPackSize = (float) ($it->pack_size_snapshot ?? 0);
            $itUnits = $it->units_received !== null
                ? (float) $it->units_received
                : ($itPackSize > 0 ? ((float) $it->total_quantity / $itPackSize) : (float) $it->total_quantity);

            if ($it->source_type === 'opening') {
                $g['opening_stock'] += (float) $it->total_quantity;
                $g['opening_units'] += $itUnits;
            } elseif ($it->source_type === 'inbound' && $inRange) {
                $g['inbound_stock'] += (float) $it->total_quantity;
                $g['inbound_units_total'] += $itUnits;
            }

            $g['outbound_stock'] += (float) $it->qty_out;
            $g['outbound_units'] += (float) $it->units_out;
            $g['balance_stock'] += (float) $it->balance_quantity;

            if ((float) $it->balance_quantity > 0 && $it->created_at) {
                if (!$g['first_inbound_date'] || $it->created_at < $g['first_inbound_date']) {
                    $g['first_inbound_date'] = $it->created_at;
                }
            }
            unset($g);
        }

        $rows = collect();
        foreach ($groups as $g) {
            if ($g['opening_stock'] <= 0 && $g['inbound_stock'] <= 0 && $g['outbound_stock'] <= 0 && $g['balance_stock'] <= 0) {
                continue;
            }
            $product = $productsById[$g['product_id']];
            $packSize = (float) $product->pack_size;

            $rows->push([
                'product_id' => $product->id,
                'item_code' => $product->item_code,
                'product_name' => $product->name,
                'category' => $product->category?->name ?? '-',
                'uom' => $product->uom?->name ?? '-',
                'packing' => $product->packingType?->name ?? '-',
                'pack_size' => $product->pack_size,
                'warehouse_id' => $g['warehouse_id'],
                'warehouse_name' => $g['warehouse_name'],
                'po_no' => $g['po_no'],
                'vendor_batch' => $g['vendor_batch'],
                'sap_batch' => implode(', ', array_keys($g['sap_batches'])),
                'mfg_date' => $g['mfg_date'],
                'expiry_date' => $g['expiry_date'],
                'opening_stock' => round($g['opening_stock'], 4),
                'opening_units' => round($g['opening_units'], 2),
                'inbound_stock' => round($g['inbound_stock'], 4),
                'inbound_units_total' => round($g['inbound_units_total'], 2),
                'outbound_stock' => round($g['outbound_stock'], 4),
                'outbound_units' => round($g['outbound_units'], 2),
                'balance_stock' => round($g['balance_stock'], 4),
                'inbound_units' => $packSize > 0 ? round($g['balance_stock'] / $packSize) : 0,
                'first_inbound_date' => $g['first_inbound_date'],
            ]);
        }

        return $rows->sortBy([
            ['product_name', 'asc'],
            ['warehouse_name', 'asc'],
            ['expiry_date', 'asc'],
            ['vendor_batch', 'asc'],
        ])->values();
    }

    /**
     * Active warehouse stock summary (current balance > 0) for All Stocks cards.
     * Mirrors Warehouse Stock report's Warehouses, Total Pallets and Total Balance.
     */
    private function buildActiveWarehouseSummary(Request $request): array
    {
        $query = DB::table('stock_in_items')
            ->join('products', 'stock_in_items.product_id', '=', 'products.id')
            ->join('warehouses', 'stock_in_items.warehouse_id', '=', 'warehouses.id')
            ->leftJoin('warehouse_rows', 'stock_in_items.warehouse_row_id', '=', 'warehouse_rows.id')
            ->where('stock_in_items.balance_quantity', '>', 0.0001)
            ->when(\App\Support\ActiveStockGroup::id(), fn($q, $gid) => $q->where('products.product_group_id', $gid))
            ->select(
                'stock_in_items.id',
                'stock_in_items.product_id',
                'stock_in_items.warehouse_id',
                'warehouses.name as warehouse_name',
                'warehouse_rows.row_name',
                'warehouse_rows.pallet_capacity',
                'stock_in_items.balance_quantity',
                'stock_in_items.pallets_used',
                'stock_in_items.pallet_start',
                'stock_in_items.units_received as units',
                'stock_in_items.total_quantity as quantity',
                'stock_in_items.pack_size_snapshot',
                'products.cartons_per_pallet'
            );

        if ($request->filled('warehouse_id')) {
            $query->where('stock_in_items.warehouse_id', $request->warehouse_id);
        }
        if ($request->filled('product_id')) {
            $query->where('stock_in_items.product_id', $request->product_id);
        }
        if ($request->filled('category_id')) {
            $query->where('products.product_category_id', $request->category_id);
        }
        if ($request->filled('search')) {
            $search = trim($request->search);
            $query->where(function ($q) use ($search) {
                $q->where('products.item_code', 'like', '%' . $search . '%')
                    ->orWhere('products.name', 'like', '%' . $search . '%')
                    ->orWhere('stock_in_items.sap_batch', 'like', '%' . $search . '%')
                    ->orWhere('stock_in_items.vendor_batch', 'like', '%' . $search . '%')
                    ->orWhere('stock_in_items.po_no', 'like', '%' . $search . '%');
            });
        }
        if ($request->filled('date_from')) {
            $query->whereDate('stock_in_items.created_at', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $query->whereDate('stock_in_items.created_at', '<=', $request->date_to);
        }

        $items = $query->orderBy('stock_in_items.warehouse_row_id')
            ->orderBy('stock_in_items.id')
            ->get();

        // Count actual pallets holding stock using the same FIFO expansion and
        // balance reconciliation as the Stock Ledger (single source of truth).
        $expandedItems = $this->expandLedgerInboundEntries($items);
        $totalPallets = $expandedItems->filter(function ($entry) {
            return (float) $entry->balance_quantity > 0.0001;
        })->count();

        $totalWarehouseUnits = 0.0;
        foreach ($items as $item) {
            $balance = (float) $item->balance_quantity;
            if ($balance <= 0.0001) {
                continue;
            }

            $totalWarehouseUnits += ((float) $item->pack_size_snapshot > 0)
                ? ($balance / (float) $item->pack_size_snapshot)
                : $balance;
        }

        return [
            'total_warehouses' => $items->unique('warehouse_id')->count(),
            'total_pallets' => $totalPallets,
            'total_warehouse_qty' => (float) $items->sum('balance_quantity'),
            'total_warehouse_units' => round($totalWarehouseUnits, 2),
        ];
    }

    /**
     * All Stocks Report - Batch-wise stock overview
     */
    public function allStocks(Request $request)
    {
        $warehouses = \App\Models\Warehouse::orderBy('name')->get();
        $products = \App\Models\Product::orderBy('name')->get();
        $categories = \App\Models\ProductCategory::orderBy('name')->get();

        $stockReport = $this->buildBatchWiseStockReport($request);
        $activeSummary = $this->buildActiveWarehouseSummary($request);

        $summary = [
            'total_products' => $stockReport->unique('product_id')->count(),
            'total_batches' => $stockReport->count(),
            'total_opening' => $stockReport->sum('opening_stock'),
            'total_opening_units' => $stockReport->sum('opening_units'),
            'total_inbound' => $stockReport->sum('inbound_stock'),
            'total_inbound_units' => $stockReport->sum('inbound_units_total'),
            'total_outbound' => $stockReport->sum('outbound_stock'),
            'total_outbound_units' => $stockReport->sum('outbound_units'),
            'total_balance' => $stockReport->sum('balance_stock'),
            'total_warehouses' => $activeSummary['total_warehouses'],
            'total_pallets' => $activeSummary['total_pallets'],
            'total_warehouse_qty' => $activeSummary['total_warehouse_qty'],
            'total_warehouse_units' => $activeSummary['total_warehouse_units'],
        ];

        return view('reports.all_stocks', compact('stockReport', 'warehouses', 'products', 'categories', 'summary'));
    }

    public function currentStock(Request $request)
    {
        $warehouses = \App\Models\Warehouse::orderBy('name')->get();
        $products = \App\Models\Product::orderBy('name')->get();
        $categories = \App\Models\ProductCategory::orderBy('name')->get();

        $query = DB::table('stock_in_items')
            ->join('products', 'stock_in_items.product_id', '=', 'products.id')
            ->join('warehouses', 'stock_in_items.warehouse_id', '=', 'warehouses.id')
            ->leftJoin('warehouse_rows', 'stock_in_items.warehouse_row_id', '=', 'warehouse_rows.id')
            ->leftJoin('product_categories', 'products.product_category_id', '=', 'product_categories.id')
            ->leftJoin('uoms', 'products.uom_id', '=', 'uoms.id')
            ->where('stock_in_items.balance_quantity', '>', 0.001)
            ->when(\App\Support\ActiveStockGroup::id(), fn($q, $gid) => $q->where('products.product_group_id', $gid))
            ->select(
                'stock_in_items.id',
                'products.item_code',
                'products.name as product_name',
                'product_categories.name as category_name',
                'uoms.name as uom_name',
                'warehouses.id as warehouse_id',
                'warehouses.name as warehouse_name',
                'warehouse_rows.row_name as row_name',
                'stock_in_items.sap_batch',
                'stock_in_items.vendor_batch',
                'stock_in_items.po_no',
                'stock_in_items.ibd_no',
                'stock_in_items.mfg_date',
                'stock_in_items.expiry_date',
                'stock_in_items.balance_quantity as quantity',
                'stock_in_items.pack_size_snapshot as pack_size',
                'stock_in_items.pallet_start',
                'stock_in_items.pallets_used',
                'stock_in_items.quality_clearance',
                'stock_in_items.created_at'
            );

        if ($request->filled('warehouse_id')) {
            $query->where('stock_in_items.warehouse_id', $request->warehouse_id);
        }
        if ($request->filled('product_id')) {
            $query->where('stock_in_items.product_id', $request->product_id);
        }
        if ($request->filled('category_id')) {
            $query->where('products.product_category_id', $request->category_id);
        }
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function($q) use ($search) {
                $q->where('products.item_code', 'like', '%'.$search.'%')
                  ->orWhere('products.name', 'like', '%'.$search.'%')
                  ->orWhere('stock_in_items.sap_batch', 'like', '%'.$search.'%')
                  ->orWhere('stock_in_items.vendor_batch', 'like', '%'.$search.'%');
            });
        }

        $items = $query->orderBy('warehouses.name')
            ->orderBy('warehouse_rows.row_name')
            ->orderBy('stock_in_items.pallet_start')
            ->get();

        // Build row letter mapping for warehouse display formatting
        $rowLetterMap = \App\Models\WarehouseRow::getRowLetterMap();
        $rowDigitsMap = \App\Models\WarehouseRow::getRowDigitsMap();

        // Format warehouse display using actual pallet balances (FIFO-aware)
        foreach ($items as $item) {
            $item->warehouse_display = 'Ã¢â‚¬â€';
            if ($item->pallet_start !== null && $item->row_name) {
                $whId = $item->warehouse_id;
                $rowKey = $whId . '-' . $item->row_name;
                $rowLetter = $rowLetterMap[$rowKey] ?? '';
                if ($rowLetter) {
                    $whPrefix = \App\Models\Warehouse::getPrefix($whId, $item->warehouse_name, $item->row_name);
                    
                    // Use StockInItem model to get actual per-pallet balances (FIFO drain aware)
                    $stockInItem = \App\Models\StockInItem::with('product')->find($item->id);
                    if ($stockInItem) {
                        $palletBalances = $stockInItem->getPalletBalances();
                        // Keys are 0-based pallet indices relative to pallet_start
                        $activeIndices = array_keys($palletBalances);
                        if (!empty($activeIndices)) {
                            $firstActiveIdx = min($activeIndices);
                            $lastActiveIdx = max($activeIndices);
                            $pStart = (int) $item->pallet_start;
                            $actualStart = $pStart + $firstActiveIdx;
                            $actualEnd = $pStart + $lastActiveIdx;
                            
                            $startName = $rowLetter . str_pad($actualStart, $rowDigitsMap[$rowKey] ?? 3, '0', STR_PAD_LEFT);
                            if ($actualStart < $actualEnd) {
                                $endName = $rowLetter . str_pad($actualEnd, $rowDigitsMap[$rowKey] ?? 3, '0', STR_PAD_LEFT);
                                $item->warehouse_display = "{$whPrefix}.{$startName} to {$endName}";
                            } else {
                                $item->warehouse_display = "{$whPrefix}.{$startName}";
                            }
                        }
                    }
                }
            }
        }

        $summary = [
            'total_products' => $items->unique('item_code')->count(),
            'total_balance_qty' => $items->sum('quantity'),
            'total_balance_units' => $items->sum(function($item) {
                return $item->pack_size > 0 ? round($item->quantity / $item->pack_size) : 0;
            }),
        ];

        return view('reports.current_stock', compact('items', 'warehouses', 'products', 'categories', 'summary'));
    }

    public function currentStockExport(Request $request)
    {
        $query = DB::table('stock_in_items')
            ->join('products', 'stock_in_items.product_id', '=', 'products.id')
            ->join('warehouses', 'stock_in_items.warehouse_id', '=', 'warehouses.id')
            ->leftJoin('warehouse_rows', 'stock_in_items.warehouse_row_id', '=', 'warehouse_rows.id')
            ->leftJoin('product_categories', 'products.product_category_id', '=', 'product_categories.id')
            ->leftJoin('uoms', 'products.uom_id', '=', 'uoms.id')
            ->leftJoin('packing_types', 'products.packing_type_id', '=', 'packing_types.id')
            ->where('stock_in_items.balance_quantity', '>', 0.001)
            ->when(\App\Support\ActiveStockGroup::id(), fn($q, $gid) => $q->where('products.product_group_id', $gid))
            ->select(
                'stock_in_items.id',
                'products.item_code',
                'products.name as product_name',
                'product_categories.name as category_name',
                'uoms.name as uom_name',
                'packing_types.name as packing_name',
                'warehouses.name as warehouse_name',
                'warehouse_rows.row_name as row_name',
                'stock_in_items.sap_batch',
                'stock_in_items.vendor_batch',
                'stock_in_items.po_no',
                'stock_in_items.ibd_no',
                'stock_in_items.mfg_date',
                'stock_in_items.expiry_date',
                'stock_in_items.balance_quantity as quantity',
                'stock_in_items.pack_size_snapshot as pack_size',
                'stock_in_items.pallet_start',
                'stock_in_items.pallets_used',
                'stock_in_items.quality_clearance',
                'stock_in_items.created_at'
            );

        if ($request->filled('warehouse_id')) {
            $query->where('stock_in_items.warehouse_id', $request->warehouse_id);
        }
        if ($request->filled('product_id')) {
            $query->where('stock_in_items.product_id', $request->product_id);
        }
        if ($request->filled('category_id')) {
            $query->where('products.product_category_id', $request->category_id);
        }
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function($q) use ($search) {
                $q->where('products.item_code', 'like', '%'.$search.'%')
                  ->orWhere('products.name', 'like', '%'.$search.'%')
                  ->orWhere('stock_in_items.sap_batch', 'like', '%'.$search.'%')
                  ->orWhere('stock_in_items.vendor_batch', 'like', '%'.$search.'%');
            });
        }

        $items = $query->orderBy('warehouses.name')
            ->orderBy('warehouse_rows.row_name')
            ->orderBy('stock_in_items.pallet_start')
            ->get();

        $rowLetterMap = \App\Models\WarehouseRow::getRowLetterMap();
        $rowDigitsMap = \App\Models\WarehouseRow::getRowDigitsMap();

        foreach ($items as $item) {
            $item->warehouse_display = 'Ã¢â‚¬â€';
            if ($item->pallet_start !== null && $item->row_name) {
                $wh = DB::table('warehouses')->where('name', $item->warehouse_name)->first();
                if ($wh) {
                    $rowKey = $wh->id . '-' . $item->row_name;
                    $rowLetter = $rowLetterMap[$rowKey] ?? '';
                    if ($rowLetter) {
                        $whPrefix = \App\Models\Warehouse::getPrefix($wh->id, $wh->name ?? $item->warehouse_name, $item->row_name);
                        $originalPallets = (int) ($item->pallets_used ?: 1);
                        $pStart = (int) $item->pallet_start;
                        $startName = $rowLetter . str_pad($pStart, $rowDigitsMap[$rowKey] ?? 3, '0', STR_PAD_LEFT);
                        if ($originalPallets > 1) {
                            $endName = $rowLetter . str_pad($pStart + $originalPallets - 1, $rowDigitsMap[$rowKey] ?? 3, '0', STR_PAD_LEFT);
                            $item->warehouse_display = "{$whPrefix}.{$startName} to {$endName}";
                        } else {
                            $item->warehouse_display = "{$whPrefix}.{$startName}";
                        }
                    }
                }
            }
        }

        $filename = 'current_stock_report_' . date('Y-m-d_His') . '.xls';
        $headers = [
            'Content-Type'        => 'application/vnd.ms-excel; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Pragma'              => 'no-cache',
            'Expires'             => '0',
        ];

        $callback = function() use ($items) {
            echo '<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:x="urn:schemas-microsoft-com:office:excel" xmlns="http://www.w3.org/TR/REC-html40">';
            echo '<head><meta http-equiv="Content-Type" content="text/html; charset=utf-8" />';
            echo '<style>
                table { border-collapse: collapse; font-family: Calibri, sans-serif; font-size: 11pt; }
                th { background-color: #198754; color: #ffffff; font-weight: bold; border: 1px solid #c0c0c0; padding: 6px; text-align: center; }
                td { border: 1px solid #e0e0e0; padding: 6px; }
                .text-left { text-align: left; }
                .text-center { text-align: center; }
                .text-right { text-align: right; }
                .bg-light-green { background-color: #e8f5e9; }
                .bold { font-weight: bold; }
                .num-fmt { mso-number-format:"\#\,\#\#0\.00"; }
                .int-fmt { mso-number-format:"\#\,\#\#0"; }
            </style></head>';
            echo '<body>';
            echo '<table>';
            echo '<thead>';
            echo '<tr>';
            echo '<th>Item Code</th>';
            echo '<th>Product Name</th>';
            echo '<th>Category</th>';
            echo '<th>Warehouse</th>';
            echo '<th>Location / Pallet</th>';
            echo '<th>SAP Batch</th>';
            echo '<th>Vendor Batch</th>';
            echo '<th>PO #</th>';
            echo '<th>IBD #</th>';
            echo '<th>MFG Date</th>';
            echo '<th>Expiry Date</th>';
            echo '<th>UOM</th>';
            echo '<th>Packing</th>';
            echo '<th>Pack Size</th>';
            echo '<th>QC Status</th>';
            echo '<th>Available Units</th>';
            echo '<th>Balance Stock</th>';
            echo '</tr>';
            echo '</thead>';
            echo '<tbody>';

            foreach ($items as $item) {
                $units = $item->pack_size > 0 ? round($item->quantity / $item->pack_size) : 0;
                $mfg = $item->mfg_date ? \Carbon\Carbon::parse($item->mfg_date)->format('d.m.Y') : 'Ã¢â‚¬â€';
                $exp = $item->expiry_date ? \Carbon\Carbon::parse($item->expiry_date)->format('d.m.Y') : 'Ã¢â‚¬â€';
                $packSize = $item->pack_size !== null
                    ? rtrim(rtrim(number_format((float) $item->pack_size, 3, '.', ''), '0'), '.')
                    : '';

                echo '<tr>';
                echo '<td class="text-center font-monospace">' . htmlspecialchars($item->item_code) . '</td>';
                echo '<td class="text-left bold">' . htmlspecialchars($item->product_name) . '</td>';
                echo '<td class="text-left">' . htmlspecialchars($item->category_name ?? 'Ã¢â‚¬â€') . '</td>';
                echo '<td class="text-center">' . htmlspecialchars($item->warehouse_name) . '</td>';
                echo '<td class="text-center bold">' . htmlspecialchars($item->warehouse_display) . '</td>';
                echo '<td class="text-center font-monospace text-primary">' . htmlspecialchars($item->sap_batch ?? 'Ã¢â‚¬â€') . '</td>';
                echo '<td class="text-center font-monospace text-secondary">' . htmlspecialchars($item->vendor_batch ?? 'Ã¢â‚¬â€') . '</td>';
                echo '<td class="text-center">' . htmlspecialchars($item->po_no ?? 'Ã¢â‚¬â€') . '</td>';
                echo '<td class="text-center">' . htmlspecialchars($item->ibd_no ?? 'Ã¢â‚¬â€') . '</td>';
                echo '<td class="text-center">' . $mfg . '</td>';
                echo '<td class="text-center">' . $exp . '</td>';
                echo '<td class="text-center">' . htmlspecialchars($item->uom_name ?? '-') . '</td>';
                echo '<td class="text-center">' . htmlspecialchars($item->packing_name ?? '-') . '</td>';
                echo '<td class="text-center">' . htmlspecialchars($packSize !== '' ? $packSize : '-') . '</td>';
                echo '<td class="text-center">' . htmlspecialchars(ucfirst($item->quality_clearance)) . '</td>';
                echo '<td class="text-right int-fmt bold bg-light-green">' . $units . '</td>';
                echo '<td class="text-right num-fmt bold bg-light-green">' . $item->quantity . '</td>';
                echo '</tr>';
            }

            echo '</tbody>';
            echo '</table>';
            echo '</body>';
            echo '</html>';
        };

        return response()->stream($callback, 200, $headers);
    }

    public function allStocksExport(Request $request)
    {
        $rows = $this->buildBatchWiseStockReport($request);

        $filename = 'all_stocks_report_' . date('Y-m-d_His') . '.xls';
        $headers = [
            'Content-Type'        => 'application/vnd.ms-excel; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Pragma'              => 'no-cache',
            'Expires'             => '0',
        ];

        $callback = function() use ($rows) {
            $fmtDate = function ($d) {
                return $d ? \Carbon\Carbon::parse($d)->format('d.m.Y') : 'â€”';
            };

            echo '<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:x="urn:schemas-microsoft-com:office:excel" xmlns="http://www.w3.org/TR/REC-html40">';
            echo '<head><meta http-equiv="Content-Type" content="text/html; charset=utf-8" />';
            echo '<style>
                table { border-collapse: collapse; font-family: Calibri, sans-serif; font-size: 11pt; }
                th { background-color: #0d6efd; color: #ffffff; font-weight: bold; border: 1px solid #c0c0c0; padding: 6px; text-align: center; }
                td { border: 1px solid #e0e0e0; padding: 6px; }
                .text-left { text-align: left; }
                .text-center { text-align: center; }
                .text-right { text-align: right; }
                .bg-light-blue { background-color: #f0f8ff; }
                .bg-light-green { background-color: #e8f5e9; }
                .bg-light-yellow { background-color: #fffde7; }
                .bold { font-weight: bold; }
                .txt { mso-number-format:"\@"; }
                .num-fmt { mso-number-format:"\#\,\#\#0\.00"; }
                .int-fmt { mso-number-format:"\#\,\#\#0"; }
            </style></head>';
            echo '<body>';
            echo '<table>';
            echo '<thead>';
            echo '<tr>';
            echo '<th>Item Code</th>';
            echo '<th>Product Name</th>';
            echo '<th>Category</th>';
            echo '<th>Warehouse</th>';
            echo '<th>PO</th>';
            echo '<th>Vendor Batch</th>';
            echo '<th>SAP Batch</th>';
            echo '<th>MFG Date</th>';
            echo '<th>Expiry Date</th>';
            echo '<th>UOM</th>';
            echo '<th>Packing</th>';
            echo '<th>Pack Size</th>';
            echo '<th style="background-color: #6c757d;">Opening Stock</th>';
            echo '<th style="background-color: #0dcaf0; color: #000;">Inbound Stock</th>';
            echo '<th style="background-color: #31d2f2; color: #000;">Available Units</th>';
            echo '<th style="background-color: #ffc107; color: #000;">Outbound Stock</th>';
            echo '<th style="background-color: #198754;">Balance Stock</th>';
            echo '<th>Days in WH</th>';
            echo '</tr>';
            echo '</thead>';
            echo '<tbody>';

            foreach ($rows as $r) {
                $days = $r['first_inbound_date']
                    ? now()->startOfDay()->diffInDays(\Carbon\Carbon::parse($r['first_inbound_date'])->startOfDay())
                    : 'â€”';

                echo '<tr>';
                echo '<td class="text-center txt">' . htmlspecialchars($r['item_code']) . '</td>';
                echo '<td class="text-left bold">' . htmlspecialchars($r['product_name']) . '</td>';
                echo '<td class="text-left">' . htmlspecialchars($r['category']) . '</td>';
                echo '<td class="text-left">' . htmlspecialchars($r['warehouse_name'] ?? 'â€”') . '</td>';
                echo '<td class="text-center txt">' . htmlspecialchars($r['po_no'] ?: 'â€”') . '</td>';
                echo '<td class="text-center txt">' . htmlspecialchars($r['vendor_batch'] ?: 'â€”') . '</td>';
                echo '<td class="text-center txt">' . htmlspecialchars($r['sap_batch'] ?: 'â€”') . '</td>';
                echo '<td class="text-center">' . $fmtDate($r['mfg_date']) . '</td>';
                echo '<td class="text-center">' . $fmtDate($r['expiry_date']) . '</td>';
                echo '<td class="text-center">' . htmlspecialchars($r['uom']) . '</td>';
                echo '<td class="text-center">' . htmlspecialchars($r['packing']) . '</td>';
                echo '<td class="text-center int-fmt">' . htmlspecialchars((string) $r['pack_size']) . '</td>';
                echo '<td class="text-right num-fmt bg-light-blue">' . $r['opening_stock'] . '</td>';
                echo '<td class="text-right num-fmt bg-light-blue">' . $r['inbound_stock'] . '</td>';
                echo '<td class="text-right int-fmt bg-light-yellow bold">' . $r['inbound_units'] . '</td>';
                echo '<td class="text-right num-fmt bg-light-yellow">' . $r['outbound_stock'] . '</td>';
                echo '<td class="text-right num-fmt bg-light-green bold">' . $r['balance_stock'] . '</td>';
                echo '<td class="text-center">' . $days . '</td>';
                echo '</tr>';
            }

            echo '</tbody>';
            echo '</table>';
            echo '</body>';
            echo '</html>';
        };

        return response()->stream($callback, 200, $headers);
    }

    /**
     * Get stock details for a product (AJAX)
     */
    public function stockDetails($productId, Request $request)
    {
        $product = \App\Models\Product::with(['category', 'uom', 'packingType'])->findOrFail($productId);

        // Get opening stock batches with vendor, transporter, vehicle, etc.
        $openingBatches = DB::table('stock_in_items')
            ->join('stock_ins', 'stock_in_items.stock_in_id', '=', 'stock_ins.id')
            ->join('warehouses', 'stock_in_items.warehouse_id', '=', 'warehouses.id')
            ->leftJoin('vendors', 'stock_ins.vendor_id', '=', 'vendors.id')
            ->leftJoin('transporters', 'stock_ins.transporter_id', '=', 'transporters.id')
            ->leftJoin('warehouse_rows', 'stock_in_items.warehouse_row_id', '=', 'warehouse_rows.id')
            ->where('stock_ins.source_type', 'opening')
            ->where('stock_in_items.product_id', $productId)
            ->select(
                'warehouses.name as warehouse_name',
                'vendors.name as vendor_name',
                'transporters.name as transporter_name',
                'stock_ins.vehicle_no',
                'stock_ins.vehicle_size',
                'stock_ins.driver_name',
                'stock_ins.driver_mobile',
                'stock_in_items.sap_batch',
                'stock_in_items.stock_in_id as stock_in_id',
                'stock_in_items.vendor_batch',
                'stock_in_items.ibd_no',
                'stock_in_items.po_no',
                'stock_in_items.units_received',
                'stock_in_items.total_quantity',
                'stock_in_items.balance_quantity',
                'stock_in_items.pack_size_snapshot',
                'stock_in_items.pallets_used',
                'stock_in_items.sound_stock',
                'stock_in_items.block_stock',
                'stock_in_items.hold_stock',
                'stock_in_items.mfg_date',
                'stock_in_items.expiry_date',
                'stock_in_items.remarks',
                'stock_ins.inbound_invoice_no',
                'warehouse_rows.row_name',
                'stock_in_items.quality_clearance',
                'stock_in_items.pallet_start',
                'stock_in_items.created_at'
            )
            ->get();

        // Get inbound batches with vendor, transporter, vehicle, etc.
        $inboundBatches = DB::table('stock_in_items')
            ->join('stock_ins', 'stock_in_items.stock_in_id', '=', 'stock_ins.id')
            ->join('warehouses', 'stock_in_items.warehouse_id', '=', 'warehouses.id')
            ->leftJoin('vendors', 'stock_ins.vendor_id', '=', 'vendors.id')
            ->leftJoin('transporters', 'stock_ins.transporter_id', '=', 'transporters.id')
            ->leftJoin('warehouse_rows', 'stock_in_items.warehouse_row_id', '=', 'warehouse_rows.id')
            ->where('stock_ins.source_type', 'inbound')
            ->where('stock_in_items.product_id', $productId)
            ->select(
                'warehouses.name as warehouse_name',
                'vendors.name as vendor_name',
                'transporters.name as transporter_name',
                'stock_ins.vehicle_no',
                'stock_ins.vehicle_size',
                'stock_ins.driver_name',
                'stock_ins.driver_mobile',
                'stock_in_items.sap_batch',
                'stock_in_items.stock_in_id as stock_in_id',
                'stock_in_items.vendor_batch',
                'stock_in_items.ibd_no',
                'stock_in_items.po_no',
                'stock_in_items.units_received',
                'stock_in_items.total_quantity',
                'stock_in_items.balance_quantity',
                'stock_in_items.pack_size_snapshot',
                'stock_in_items.pallets_used',
                'stock_in_items.sound_stock',
                'stock_in_items.block_stock',
                'stock_in_items.hold_stock',
                'stock_in_items.mfg_date',
                'stock_in_items.expiry_date',
                'stock_in_items.remarks',
                'stock_ins.inbound_invoice_no',
                'warehouse_rows.row_name',
                'stock_in_items.quality_clearance',
                'stock_in_items.pallet_start',
                'stock_in_items.created_at'
            )
            ->get();

        // Get outbound records with transporter, vehicle, etc. (no vendor on stock_outs table)
        $outboundRecords = DB::table('stock_out_items')
            ->join('stock_outs', 'stock_out_items.stock_out_id', '=', 'stock_outs.id')
            ->join('warehouses', 'stock_outs.warehouse_id', '=', 'warehouses.id')
            ->leftJoin('customers', 'stock_outs.customer_id', '=', 'customers.id')
            ->leftJoin('transporters', 'stock_outs.transporter_id', '=', 'transporters.id')
            ->leftJoin('warehouse_rows', 'stock_out_items.warehouse_row_id', '=', 'warehouse_rows.id')
            ->where('stock_out_items.product_id', $productId)
            ->select(
                'warehouses.name as warehouse_name',
                'customers.name as customer_name',
                'transporters.name as transporter_name',
                'stock_outs.vehicle_no',
                'stock_outs.vehicle_size',
                'stock_outs.driver_name',
                'stock_outs.driver_mobile',
                'stock_outs.source_type',
                'stock_out_items.stock_out_id as stock_out_id',
                'stock_out_items.sap_batch',
                'stock_out_items.vendor_batch',
                'stock_out_items.po_no',
                'stock_out_items.ibd_no',
                'stock_out_items.dispatch_quantity',
                'stock_out_items.units_dispatch',
                'stock_out_items.pack_size_snapshot',
                'stock_out_items.pallet_position',
                'stock_out_items.created_at',
                'warehouse_rows.row_name'
            )
            ->get();

        return response()->json([
            'product' => $product,
            'opening_batches' => $openingBatches,
            'inbound_batches' => $inboundBatches,
            'outbound_records' => $outboundRecords,
        ]);
    }

    /**
     * Stock Ledger Report - Detailed batch-level transactions
     */
    private function applyLedgerInboundSourceTypes($inboundQuery, Request $request): array
    {
        $selectedTypes = $request->filled('source_type') ? (array) $request->source_type : [];
        $regularTypes = array_values(array_diff($selectedTypes, ['expired', 'near_expiry']));
        $hasExpiredType = in_array('expired', $selectedTypes, true);
        $hasNearExpiryType = in_array('near_expiry', $selectedTypes, true);

        if (!empty($regularTypes)) {
            $inboundQuery->whereIn('stock_ins.source_type', $regularTypes);
        }
        if ($hasExpiredType || $hasNearExpiryType) {
            $todayDate = now()->toDateString();
            $nearExpiryEnd = now()->addMonths(3)->toDateString();
            $inboundQuery->where('stock_in_items.balance_quantity', '>', 0)
                ->whereNotNull('stock_in_items.expiry_date')
                ->where(function ($q) use ($hasExpiredType, $hasNearExpiryType, $todayDate, $nearExpiryEnd) {
                    if ($hasExpiredType) {
                        $q->orWhere('stock_in_items.expiry_date', '<', $todayDate);
                    }
                    if ($hasNearExpiryType) {
                        $q->orWhere(function ($nq) use ($todayDate, $nearExpiryEnd) {
                            $nq->where('stock_in_items.expiry_date', '>=', $todayDate)
                               ->where('stock_in_items.expiry_date', '<=', $nearExpiryEnd);
                        });
                    }
                });
        }

        return [$selectedTypes, $regularTypes, $hasExpiredType, $hasNearExpiryType];
    }

    /**
     * Apply a text search to a stock ledger query.
     *
     * When the search term is an exact item code it is matched exactly, so
     * sibling variants (e.g. "67012580.D") are not returned while searching
     * the base code "67012580". If no exact code exists the term falls back
     * to a partial (LIKE) match so partial searches keep working.
     */
    private function applyLedgerSearch($query, string $search, string $itemBatchTable, string $invoiceColumn): void
    {
        $search = trim($search);
        if ($search === '') {
            return;
        }

        $exactItemCode = DB::table('products')->where('item_code', $search)->exists();

        $query->where(function ($q) use ($search, $exactItemCode, $itemBatchTable, $invoiceColumn) {
            if ($exactItemCode) {
                $q->where('products.item_code', $search);
            } else {
                $q->where('products.item_code', 'like', '%' . $search . '%');
            }

            $q->orWhere('products.name', 'like', '%' . $search . '%')
              ->orWhere($itemBatchTable . '.sap_batch', 'like', '%' . $search . '%')
              ->orWhere($itemBatchTable . '.vendor_batch', 'like', '%' . $search . '%')
              ->orWhere($invoiceColumn, 'like', '%' . $search . '%');
        });
    }

    public function stockLedger(Request $request)
    {
        $warehouses = \App\Models\Warehouse::orderBy('name')->get();
        $products = \App\Models\Product::with(['category', 'uom', 'packingType'])->orderBy('name')->get();
        $categories = \App\Models\ProductCategory::orderBy('name')->get();
        $vendors = \App\Models\Vendor::orderBy('name')->get();
        $customers = \App\Models\Customer::orderBy('name')->get();

        $inboundInvoicesList = DB::table('stock_ins')
            ->whereNotNull('inbound_invoice_no')
            ->where('inbound_invoice_no', '!=', '')
            ->whereIn('source_type', ['inbound'])
            ->distinct()
            ->pluck('inbound_invoice_no')
            ->sort()
            ->values();

        $dispatchNosList = DB::table('stock_outs')
            ->whereNotNull('dispatched_invoice_no')
            ->where('dispatched_invoice_no', '!=', '')
            ->distinct()
            ->pluck('dispatched_invoice_no')
            ->sort()
            ->values();

        $recordIdsList = DB::table('stock_ins')
            ->where('source_type', 'opening')
            ->pluck('id')
            ->sort()
            ->values();

        // Build ledger entries (combining inbound + outbound)
        $ledgerEntries = collect();

        // ===== INBOUND ENTRIES (Opening + Inbound) =====
        $inboundQuery = DB::table('stock_in_items')
            ->join('stock_ins', 'stock_in_items.stock_in_id', '=', 'stock_ins.id')
            ->join('products', 'stock_in_items.product_id', '=', 'products.id')
            ->when(\App\Support\ActiveStockGroup::id(), fn($q, $gid) => $q->where('products.product_group_id', $gid))
            ->join('warehouses', 'stock_in_items.warehouse_id', '=', 'warehouses.id')
            ->leftJoin('product_categories', 'products.product_category_id', '=', 'product_categories.id')
            ->leftJoin('uoms', 'products.uom_id', '=', 'uoms.id')
            ->leftJoin('vendors', 'stock_ins.vendor_id', '=', 'vendors.id')
            ->leftJoin('transporters', 'stock_ins.transporter_id', '=', 'transporters.id')
            ->leftJoin('warehouse_rows', 'stock_in_items.warehouse_row_id', '=', 'warehouse_rows.id')
            ->select(
                'stock_in_items.id',
                'stock_in_items.stock_in_id as transaction_id',
                'stock_in_items.created_at',
                DB::raw("CASE WHEN stock_in_items.remarks LIKE 'Relocated from%' OR stock_in_items.remarks LIKE 'Wizard transfer from%' THEN 'transfer' ELSE stock_ins.source_type END as source_type"),
                DB::raw("'IN' as direction"),
                'products.id as product_id',
                'products.item_code',
                'products.name as product_name',
                'product_categories.name as category_name',
                'uoms.name as uom_name',
                'warehouses.id as warehouse_id',
                'warehouses.name as warehouse_name',
                'warehouse_rows.row_name as row_name',
                'warehouse_rows.pallet_capacity',
                DB::raw('COALESCE(stock_in_items.pallets_used, 0) as pallets_used'),
                'stock_in_items.pallet_start',
                'products.cartons_per_pallet',
                'vendors.name as vendor_name',
                'transporters.name as transporter_name',
                'stock_ins.vehicle_no',
                'stock_ins.driver_name',
                'stock_ins.inbound_invoice_no',
                'stock_ins.dispatched_invoice_no as invoice_no',
                'stock_in_items.sap_batch',
                'stock_in_items.vendor_batch',
                'stock_in_items.po_no',
                'stock_in_items.ibd_no',
                'stock_in_items.mfg_date',
                'stock_in_items.expiry_date',
                'stock_in_items.units_received as units',
                'stock_in_items.pack_size_snapshot as pack_size',
                'stock_in_items.total_quantity as quantity',
                'stock_in_items.balance_quantity',
                'stock_in_items.quality_clearance as qc_status',
                'stock_in_items.sound_stock',
                'stock_in_items.block_stock',
                'stock_in_items.hold_stock',
                DB::raw('NULL as customer_name'),
                DB::raw('NULL as to_warehouse_name')
            );

        // Apply filters to inbound
        if ($request->filled('warehouse_id')) {
            $inboundQuery->where('stock_in_items.warehouse_id', $request->warehouse_id);
        }
        if ($request->filled('product_id')) {
            $inboundQuery->where('stock_in_items.product_id', $request->product_id);
        }
        if ($request->filled('category_id')) {
            $inboundQuery->where('products.product_category_id', $request->category_id);
        }
        if ($request->filled('vendor_id')) {
            $inboundQuery->where('stock_ins.vendor_id', $request->vendor_id);
        }
        if ($request->filled('date_from')) {
            $inboundQuery->whereDate('stock_in_items.created_at', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $inboundQuery->whereDate('stock_in_items.created_at', '<=', $request->date_to);
        }

        // QC Clearance filter (pending / approved / rejected)
        $qcClearanceFilter = array_values(array_filter(
            (array) $request->input('qc_clearance', []),
            fn ($v) => in_array($v, ['pending', 'approved', 'rejected'], true)
        ));
        if (!empty($qcClearanceFilter)) {
            $inboundQuery->whereIn('stock_in_items.quality_clearance', $qcClearanceFilter);
        }

        // Stock status filter (sound / block / hold)
        $stockStatusFilter = array_values(array_filter(
            (array) $request->input('stock_status', []),
            fn ($v) => in_array($v, ['sound', 'block', 'hold'], true)
        ));
        if (!empty($stockStatusFilter)) {
            $inboundQuery->where(function ($q) use ($stockStatusFilter) {
                foreach ($stockStatusFilter as $status) {
                    $q->orWhere('stock_in_items.' . $status . '_stock', 1);
                }
            });
        }

        if ($request->boolean('near_expiry')) {
            $inboundQuery->whereNotNull('stock_in_items.expiry_date')
                         ->where('stock_in_items.expiry_date', '>=', now()->toDateString())
                         ->where('stock_in_items.expiry_date', '<=', now()->addMonths(3)->toDateString());
        }

        [$selectedTypes, $regularTypes, $hasExpiredType, $hasNearExpiryType] = $this->applyLedgerInboundSourceTypes($inboundQuery, $request);

        if ($request->filled('inbound_invoice') || $request->filled('record_id') || $request->filled('dispatch_no')) {
            $inboundHasFilter = $request->filled('inbound_invoice') || $request->filled('record_id');
            if ($inboundHasFilter) {
                $inboundQuery->where(function($q) use ($request) {
                    if ($request->filled('inbound_invoice')) {
                        $q->orWhereIn('stock_ins.inbound_invoice_no', (array)$request->inbound_invoice);
                    }
                    if ($request->filled('record_id')) {
                        $q->orWhereIn('stock_ins.id', (array)$request->record_id);
                    }
                });
            } else {
                $inboundQuery->whereRaw('1 = 0');
            }
        }
        if ($request->filled('search')) {
            $this->applyLedgerSearch($inboundQuery, $request->search, 'stock_in_items', 'stock_ins.inbound_invoice_no');
        }

        $inboundData = $inboundQuery->orderBy('stock_in_items.warehouse_row_id')->orderBy('stock_in_items.id')->get();

        $inboundData = $this->expandLedgerInboundEntries($inboundData);

        // ===== OUTBOUND ENTRIES =====
        $outboundQuery = DB::table('stock_out_items')
            ->join('stock_outs', 'stock_out_items.stock_out_id', '=', 'stock_outs.id')
            ->join('products', 'stock_out_items.product_id', '=', 'products.id')
            ->when(\App\Support\ActiveStockGroup::id(), fn($q, $gid) => $q->where('products.product_group_id', $gid))
            ->join('warehouses', 'stock_outs.warehouse_id', '=', 'warehouses.id')
            ->leftJoin('product_categories', 'products.product_category_id', '=', 'product_categories.id')
            ->leftJoin('uoms', 'products.uom_id', '=', 'uoms.id')
            ->leftJoin('customers', 'stock_outs.customer_id', '=', 'customers.id')
            ->leftJoin('transporters', 'stock_outs.transporter_id', '=', 'transporters.id')
            ->leftJoin('warehouses as to_wh', 'stock_outs.to_warehouse_id', '=', 'to_wh.id')
            ->leftJoin('warehouse_rows', 'stock_out_items.warehouse_row_id', '=', 'warehouse_rows.id')
            ->leftJoin('stock_in_items', 'stock_out_items.stock_in_item_id', '=', 'stock_in_items.id')
            ->leftJoin('warehouse_rows as in_warehouse_rows', 'stock_in_items.warehouse_row_id', '=', 'in_warehouse_rows.id')
            ->select(
                'stock_out_items.id',
                'stock_out_items.stock_out_id as transaction_id',
                'stock_out_items.created_at',
                'stock_outs.source_type',
                DB::raw("'OUT' as direction"),
                'products.id as product_id',
                'products.item_code',
                'products.name as product_name',
                'product_categories.name as category_name',
                'uoms.name as uom_name',
                'warehouses.id as warehouse_id',
                'warehouses.name as warehouse_name',
                'warehouse_rows.row_name as row_name',
                'in_warehouse_rows.row_name as in_row_name',
                'stock_in_items.pallet_start as in_pallet_start',
                'stock_out_items.stock_in_item_id',
                'stock_out_items.pallet_position',
                DB::raw('NULL as vendor_name'),
                'transporters.name as transporter_name',
                'stock_outs.vehicle_no',
                'stock_outs.driver_name',
                DB::raw('NULL as inbound_invoice_no'),
                'stock_outs.dispatched_invoice_no as invoice_no',
                'stock_out_items.sap_batch',
                'stock_out_items.vendor_batch',
                'stock_out_items.po_no',
                'stock_out_items.ibd_no',
                'stock_out_items.mfg_date',
                'stock_out_items.expiry_date',
                'stock_out_items.units_dispatch as units',
                'stock_out_items.pack_size_snapshot as pack_size',
                'stock_out_items.dispatch_quantity as quantity',
                DB::raw('0 as balance_quantity'),
                DB::raw('NULL as qc_status'),
                'customers.name as customer_name',
                'to_wh.name as to_warehouse_name'
            );

        // Apply filters to outbound
        if ($request->filled('warehouse_id')) {
            $outboundQuery->where('stock_outs.warehouse_id', $request->warehouse_id);
        }
        if ($request->filled('product_id')) {
            $outboundQuery->where('stock_out_items.product_id', $request->product_id);
        }
        if ($request->filled('category_id')) {
            $outboundQuery->where('products.product_category_id', $request->category_id);
        }
        if ($request->filled('customer_id')) {
            $outboundQuery->where('stock_outs.customer_id', $request->customer_id);
        }
        if ($request->filled('date_from')) {
            $outboundQuery->whereDate('stock_out_items.created_at', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $outboundQuery->whereDate('stock_out_items.created_at', '<=', $request->date_to);
        }

        if ($request->filled('inbound_invoice') || $request->filled('record_id') || $request->filled('dispatch_no')) {
            $outboundHasFilter = $request->filled('dispatch_no');
            if ($outboundHasFilter) {
                $outboundQuery->whereIn('stock_outs.dispatched_invoice_no', (array)$request->dispatch_no);
            } else {
                $outboundQuery->whereRaw('1 = 0');
            }
        }
        if ($request->filled('search')) {
            $this->applyLedgerSearch($outboundQuery, $request->search, 'stock_out_items', 'stock_outs.dispatched_invoice_no');
        }

        // Only get outbound if not filtering specifically for inbound/expiry types
        // (outbound rows have no QC clearance or stock status, so skip them when those filters are used)
        if ((empty($selectedTypes) || count(array_diff($selectedTypes, ['opening', 'inbound', 'expired', 'near_expiry'])) > 0)
            && empty($qcClearanceFilter) && empty($stockStatusFilter)) {
            if (!empty($regularTypes)) {
                $outboundQuery->whereIn('stock_outs.source_type', $regularTypes);
            }
            $outboundData = $outboundQuery->get();
        } else {
            $outboundData = collect();
        }

        if (!$request->filled('source_type') || in_array('transfer', (array)$request->source_type)) {
            // transferOutQuery removed as it creates a duplicate unexploded entry which confuses users.
            // Transfer reductions are already accounted for in the inbound pallet balances.
        }

        // Format warehouse_display for outbound entries using database pallet position or fallbacks
        if ($outboundData->isNotEmpty()) {
            foreach ($outboundData as $entry) {
                $effectiveRowName = !empty($entry->row_name) ? $entry->row_name : (!empty($entry->in_row_name) ? $entry->in_row_name : null);
                $effectivePalletPos = $entry->pallet_position !== null ? (int)$entry->pallet_position : ($entry->in_pallet_start !== null ? (int)$entry->in_pallet_start : 1);

                if (!empty($effectiveRowName) && $entry->warehouse_id) {
                    $rowKey = $entry->warehouse_id . '-' . $effectiveRowName;
                    $rowLetter = $rowLetterMap[$rowKey] ?? '';
                    if ($rowLetter) {
                        $whPrefix = \App\Models\Warehouse::getPrefix($entry->warehouse_id, $entry->warehouse_name, $effectiveRowName);
                        $psPadded = str_pad($effectivePalletPos, $rowDigitsMap[$rowKey] ?? 3, '0', STR_PAD_LEFT);
                        $entry->warehouse_display = "{$whPrefix}.{$rowLetter}{$psPadded}";
                    } else {
                        $parts = preg_split('/ to /i', $effectiveRowName);
                        $firstPallet = trim($parts[0]);
                        if (preg_match('/^(.*?)(\d+)$/', $firstPallet, $matches)) {
                            $prefix = $matches[1];
                            $startNum = (int)$matches[2];
                            $digits = strlen($matches[2]);
                            $actualNum = $startNum + ($effectivePalletPos - 1);
                            $entry->warehouse_display = $prefix . sprintf("%0{$digits}d", $actualNum);
                        } else {
                            $entry->warehouse_display = $firstPallet . ($effectivePalletPos > 1 ? ' - P' . $effectivePalletPos : '');
                        }
                    }
                }
            }
        }

        // Merge and sort by date
        $ledgerEntries = $inboundData->concat($outboundData)
            ->sortByDesc('created_at')
            ->values();

        // Filter: only products with positive current balance (or when filtering by expired/near_expiry type)
        if ($request->boolean('has_stock') || $hasExpiredType || $hasNearExpiryType) {
            $ledgerEntries = $ledgerEntries->filter(function ($entry) {
                return $entry->direction === 'IN' && $entry->balance_quantity > 0;
            });
        }

        // Paginate manually
        $page = $request->get('page', 1);
        $perPage = 50;
        $total = $ledgerEntries->count();
        $paginatedEntries = $ledgerEntries->forPage($page, $perPage);

        $ledgerPaginated = new \Illuminate\Pagination\LengthAwarePaginator(
            $paginatedEntries,
            $total,
            $perPage,
            $page,
            ['path' => $request->url(), 'query' => $request->query()]
        );

        // Calculate summary from filtered ledger entries
        $filteredIn = $ledgerEntries->where('direction', 'IN');
        $filteredOut = $ledgerEntries->where('direction', 'OUT');
        $totalBalanceUnits = $filteredIn->sum(function ($entry) {
            $packSize = (float) ($entry->pack_size ?? 0);
            $bal = (float) ($entry->balance_quantity ?? 0);
            return $packSize > 0 ? ($bal / $packSize) : $bal;
        });
        $summary = [
            'total_entries' => $total,
            'total_inbound_qty' => $filteredIn->sum('quantity'),
            'total_inbound_units' => $filteredIn->sum('units'),
            'total_outbound_qty' => $filteredOut->sum('quantity'),
            'total_outbound_units' => $filteredOut->sum('units'),
            'total_balance' => $filteredIn->sum('balance_quantity'),
            'total_balance_units' => $totalBalanceUnits,
            'unique_products' => $ledgerEntries->unique('product_id')->count(),
        ];

        $inboundInvoicesList = DB::table('stock_ins')
            ->whereNotNull('inbound_invoice_no')
            ->where('inbound_invoice_no', '!=', '')
            ->whereIn('source_type', ['inbound'])
            ->distinct()
            ->pluck('inbound_invoice_no')
            ->sort()
            ->values();

        $dispatchNosList = DB::table('stock_outs')
            ->whereNotNull('dispatched_invoice_no')
            ->where('dispatched_invoice_no', '!=', '')
            ->distinct()
            ->pluck('dispatched_invoice_no')
            ->sort()
            ->values();

        $recordIdsList = DB::table('stock_ins')
            ->where('source_type', 'opening')
            ->pluck('id')
            ->sort()
            ->values();

        return view('reports.stock_ledger', compact(
            'ledgerPaginated', 'summary', 'warehouses', 'products', 'categories', 'vendors', 'customers',
            'inboundInvoicesList', 'dispatchNosList', 'recordIdsList'
        ));
    }

    /**
     * Export Stock Ledger Report to CSV
     */

    /**
     * Export Stock Ledger Report to CSV
     */
    public function stockLedgerExport(Request $request)
    {
        // ===== INBOUND ENTRIES (Opening + Inbound) =====
        $inboundQuery = DB::table('stock_in_items')
            ->join('stock_ins', 'stock_in_items.stock_in_id', '=', 'stock_ins.id')
            ->join('products', 'stock_in_items.product_id', '=', 'products.id')
            ->when(\App\Support\ActiveStockGroup::id(), fn($q, $gid) => $q->where('products.product_group_id', $gid))
            ->join('warehouses', 'stock_in_items.warehouse_id', '=', 'warehouses.id')
            ->leftJoin('product_categories', 'products.product_category_id', '=', 'product_categories.id')
            ->leftJoin('uoms', 'products.uom_id', '=', 'uoms.id')
            ->leftJoin('vendors', 'stock_ins.vendor_id', '=', 'vendors.id')
            ->leftJoin('transporters', 'stock_ins.transporter_id', '=', 'transporters.id')
            ->leftJoin('arrived_froms', 'stock_ins.arrived_from_id', '=', 'arrived_froms.id')
            ->leftJoin('packing_types', 'products.packing_type_id', '=', 'packing_types.id')
            ->leftJoin('warehouse_rows', 'stock_in_items.warehouse_row_id', '=', 'warehouse_rows.id')
            ->select(
                'stock_in_items.id',
                'stock_in_items.stock_in_id as transaction_id',
                'stock_in_items.created_at',
                DB::raw("CASE WHEN stock_in_items.remarks LIKE 'Relocated from%' OR stock_in_items.remarks LIKE 'Wizard transfer from%' THEN 'transfer' ELSE stock_ins.source_type END as source_type"),
                DB::raw("'IN' as direction"),
                'products.id as product_id',
                'products.item_code',
                'products.name as product_name',
                'product_categories.name as category_name',
                'uoms.name as uom_name',
                'packing_types.name as packing_name',
                'warehouses.id as warehouse_id',
                'warehouses.name as warehouse_name',
                'warehouse_rows.row_name as row_name',
                'warehouse_rows.pallet_capacity',
                DB::raw('COALESCE(stock_in_items.pallets_used, 0) as pallets_used'),
                'stock_in_items.pallet_start',
                'products.cartons_per_pallet',
                'vendors.name as vendor_name',
                'transporters.name as transporter_name',
                'arrived_froms.name as arrived_from_name',
                'stock_ins.vehicle_no',
                'stock_ins.vehicle_size',
                'stock_ins.driver_name',
                'stock_ins.driver_mobile',
                'stock_ins.vehicle_in_time',
                'stock_ins.vehicle_out_time',
                'stock_ins.inbound_invoice_no',
                'stock_ins.dispatched_invoice_no as invoice_no',
                'stock_ins.shipment_no',
                'stock_ins.sto_no',
                'stock_ins.delivery_no',
                'stock_ins.picker',
                'stock_ins.shipment_type',
                'stock_in_items.sap_batch',
                'stock_in_items.vendor_batch',
                'stock_in_items.po_no',
                'stock_in_items.ibd_no',
                'stock_in_items.mfg_date',
                'stock_in_items.expiry_date',
                'stock_in_items.units_received as units',
                'stock_in_items.pack_size_snapshot as pack_size',
                'stock_in_items.total_quantity as quantity',
                'stock_in_items.balance_quantity',
                'stock_in_items.sound_stock',
                'stock_in_items.block_stock',
                'stock_in_items.hold_stock',
                'stock_in_items.quality_clearance as qc_status',
                'stock_in_items.remarks as item_remarks',
                'stock_ins.remarks as general_remarks',
                DB::raw('NULL as customer_name'),
                DB::raw('NULL as to_warehouse_name')
            );

        // Apply filters to inbound
        if ($request->filled('warehouse_id')) {
            $inboundQuery->where('stock_in_items.warehouse_id', $request->warehouse_id);
        }
        if ($request->filled('product_id')) {
            $inboundQuery->where('stock_in_items.product_id', $request->product_id);
        }
        if ($request->filled('category_id')) {
            $inboundQuery->where('products.product_category_id', $request->category_id);
        }
        if ($request->filled('vendor_id')) {
            $inboundQuery->where('stock_ins.vendor_id', $request->vendor_id);
        }
        if ($request->filled('date_from')) {
            $inboundQuery->whereDate('stock_in_items.created_at', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $inboundQuery->whereDate('stock_in_items.created_at', '<=', $request->date_to);
        }

        // QC Clearance filter (pending / approved / rejected)
        $qcClearanceFilter = array_values(array_filter(
            (array) $request->input('qc_clearance', []),
            fn ($v) => in_array($v, ['pending', 'approved', 'rejected'], true)
        ));
        if (!empty($qcClearanceFilter)) {
            $inboundQuery->whereIn('stock_in_items.quality_clearance', $qcClearanceFilter);
        }

        // Stock status filter (sound / block / hold)
        $stockStatusFilter = array_values(array_filter(
            (array) $request->input('stock_status', []),
            fn ($v) => in_array($v, ['sound', 'block', 'hold'], true)
        ));
        if (!empty($stockStatusFilter)) {
            $inboundQuery->where(function ($q) use ($stockStatusFilter) {
                foreach ($stockStatusFilter as $status) {
                    $q->orWhere('stock_in_items.' . $status . '_stock', 1);
                }
            });
        }

        if ($request->boolean('near_expiry')) {
            $inboundQuery->whereNotNull('stock_in_items.expiry_date')
                         ->where('stock_in_items.expiry_date', '>=', now()->toDateString())
                         ->where('stock_in_items.expiry_date', '<=', now()->addMonths(3)->toDateString());
        }

        [$selectedTypes, $regularTypes, $hasExpiredType, $hasNearExpiryType] = $this->applyLedgerInboundSourceTypes($inboundQuery, $request);

        if ($request->filled('inbound_invoice') || $request->filled('record_id') || $request->filled('dispatch_no')) {
            $inboundHasFilter = $request->filled('inbound_invoice') || $request->filled('record_id');
            if ($inboundHasFilter) {
                $inboundQuery->where(function($q) use ($request) {
                    if ($request->filled('inbound_invoice')) {
                        $q->orWhereIn('stock_ins.inbound_invoice_no', (array)$request->inbound_invoice);
                    }
                    if ($request->filled('record_id')) {
                        $q->orWhereIn('stock_ins.id', (array)$request->record_id);
                    }
                });
            } else {
                $inboundQuery->whereRaw('1 = 0');
            }
        }
        if ($request->filled('search')) {
            $this->applyLedgerSearch($inboundQuery, $request->search, 'stock_in_items', 'stock_ins.inbound_invoice_no');
        }

        $inboundData = $inboundQuery->orderBy('stock_in_items.warehouse_row_id')->orderBy('stock_in_items.id')->get();

        // Build row-letter mapping and digits padding
        $rowLetterMap = \App\Models\WarehouseRow::getRowLetterMap();
        $rowDigitsMap = \App\Models\WarehouseRow::getRowDigitsMap();

        // Compute pallet positions per warehouse row and expand into per-pallet rows
        $rowPalletOffsets = [];
        $expandedInbound = collect();
        foreach ($inboundData as $entry) {
            $entry->pallet_end = null;
            $entry->warehouse_display = null;
            if ($entry->warehouse_id && $entry->row_name && $entry->pallets_used > 0) {
                $rowKey = $entry->warehouse_id . '-' . $entry->row_name;
                if (!isset($rowPalletOffsets[$rowKey])) {
                    $rowPalletOffsets[$rowKey] = 0;
                }
                $maxPerPallet = $entry->cartons_per_pallet ?? null;
                if ($maxPerPallet > 0 && $entry->units > 0) {
                    $requiredPallets = ceil((float)$entry->units / $maxPerPallet);
                }

                if ($entry->pallet_start !== null) {
                    $entry->pallet_end = $entry->pallet_start + $entry->pallets_used - 1;
                } else {
                    $entry->pallet_start = $rowPalletOffsets[$rowKey] + 1;
                    $entry->pallet_end = $rowPalletOffsets[$rowKey] + $entry->pallets_used;
                    $rowPalletOffsets[$rowKey] = $entry->pallet_end;
                }

                $mapKey = $entry->warehouse_id . '-' . $entry->row_name;
                $rowLetter = $rowLetterMap[$mapKey] ?? '';
                $whPrefix = \App\Models\Warehouse::getPrefix($entry->warehouse_id, $entry->warehouse_name, $entry->row_name);

                // Expand: one row per pallet with sequential carton fill
                $maxPerPallet = $entry->cartons_per_pallet ?? null;
                $totalUnits = (float) $entry->units;
                $totalQty = (float) $entry->quantity;
                $totalBalance = (float) $entry->balance_quantity;
                $remainingUnits = $totalUnits;
                $assignedQty = 0.0;
                $assignedBalance = 0.0;

                // Expand to the full pallet_end to ensure all units are distributed correctly
                $actualEnd = $entry->pallet_end;
                $numPallets = $actualEnd - $entry->pallet_start + 1;
                $palletCapacity = (int) ($entry->pallet_capacity ?? 0);

                $itemDispatches = DB::table('stock_out_items')
                    ->where('stock_in_item_id', $entry->id)
                    ->select('pallet_position', DB::raw('SUM(dispatch_quantity) as qty_out'))
                    ->groupBy('pallet_position')
                    ->get();

                $transferOutTotal = (float) DB::table('stock_transfers')
                    ->where('stock_in_item_id', $entry->id)
                    ->sum('quantity');

                $palletClones = [];
                for ($p = $entry->pallet_start; $p <= $actualEnd; $p++) {
                    $clone = clone $entry;
                    $clone->pallet_start = $p;
                    $clone->pallet_end = $p;
                    $clone->pallets_used = 1;
                    $isLast = ($p == $actualEnd);

                    if ($maxPerPallet) {
                        $perPalletUnits = min($maxPerPallet, $remainingUnits);
                    } else {
                        $perPalletUnits = $numPallets > 0 ? $entry->units / $numPallets : $entry->units;
                    }
                    $ratio = $totalUnits > 0 ? $perPalletUnits / $totalUnits : 0;
                    
                    $originalQty = $isLast ? $totalQty - $assignedQty : round($ratio * $totalQty, 4);

                    $palletDispatch = $itemDispatches->firstWhere('pallet_position', $p);
                    $qtyOut = $palletDispatch ? (float) $palletDispatch->qty_out : 0;

                    if ($transferOutTotal > 0) {
                        $canTake = min(max(0, $originalQty - $qtyOut), $transferOutTotal);
                        $qtyOut += $canTake;
                        $transferOutTotal -= $canTake;
                    }

                    $clone->units = $perPalletUnits;
                    $clone->quantity = $originalQty;
                    $clone->balance_quantity = max(0, $originalQty - $qtyOut);
                    
                    $remainingUnits -= $perPalletUnits;
                    $assignedQty += $clone->quantity;
                    $assignedBalance += $clone->balance_quantity;

                    // Cap the displayed pallet number to the physical capacity
                    $displayP = ($palletCapacity > 0 && $p > $palletCapacity) ? $palletCapacity : $p;
                    $psPadded = str_pad($displayP, $rowDigitsMap[$mapKey] ?? 3, '0', STR_PAD_LEFT);
                    if ($rowLetter) {
                        $clone->warehouse_display = "{$whPrefix}.{$rowLetter}{$psPadded}";
                    } else {
                        $parts = preg_split('/ to /i', $entry->row_name);
                        $firstPallet = trim($parts[0]);
                        if (preg_match('/^(.*?)(\d+)$/', $firstPallet, $matches)) {
                            $prefix = $matches[1];
                            $startNum = (int)$matches[2];
                            $digits = strlen($matches[2]);
                            $actualNum = $startNum + ($displayP - 1);
                            $clone->warehouse_display = $prefix . sprintf("%0{$digits}d", $actualNum);
                        } else {
                            $clone->warehouse_display = $firstPallet . ($displayP > 1 ? ' - P' . $displayP : '');
                        }
                    }
                    $palletClones[] = $clone;
                }

                $this->reconcileLedgerPalletBalances($palletClones, $totalBalance);
                foreach ($palletClones as $clone) {
                    $expandedInbound->push($clone);
                }
            } else {
                if ($entry->pallet_start !== null && $entry->warehouse_id && $entry->row_name) {
                    $mapKey = $entry->warehouse_id . '-' . $entry->row_name;
                    $rowLetter = $rowLetterMap[$mapKey] ?? '';
                    if ($rowLetter) {
                        $whPrefix = \App\Models\Warehouse::getPrefix($entry->warehouse_id, $entry->warehouse_name, $entry->row_name);
                        $psPadded = str_pad((int)$entry->pallet_start, $rowDigitsMap[$mapKey] ?? 3, '0', STR_PAD_LEFT);
                        $entry->warehouse_display = "{$whPrefix}.{$rowLetter}{$psPadded}";
                    } else {
                        $parts = preg_split('/ to /i', $entry->row_name);
                        $firstPallet = trim($parts[0]);
                        if (preg_match('/^(.*?)(\d+)$/', $firstPallet, $matches)) {
                            $prefix = $matches[1];
                            $startNum = (int)$matches[2];
                            $digits = strlen($matches[2]);
                            $actualNum = $startNum + ((int)$entry->pallet_start - 1);
                            $entry->warehouse_display = $prefix . sprintf("%0{$digits}d", $actualNum);
                        } else {
                            $entry->warehouse_display = $firstPallet;
                        }
                    }
                }
                $expandedInbound->push($entry);
            }
        }
        $inboundData = $expandedInbound;

        // ===== OUTBOUND ENTRIES =====
        $outboundQuery = DB::table('stock_out_items')
            ->join('stock_outs', 'stock_out_items.stock_out_id', '=', 'stock_outs.id')
            ->join('products', 'stock_out_items.product_id', '=', 'products.id')
            ->when(\App\Support\ActiveStockGroup::id(), fn($q, $gid) => $q->where('products.product_group_id', $gid))
            ->join('warehouses', 'stock_outs.warehouse_id', '=', 'warehouses.id')
            ->leftJoin('product_categories', 'products.product_category_id', '=', 'product_categories.id')
            ->leftJoin('uoms', 'products.uom_id', '=', 'uoms.id')
            ->leftJoin('packing_types', 'products.packing_type_id', '=', 'packing_types.id')
            ->leftJoin('customers', 'stock_outs.customer_id', '=', 'customers.id')
            ->leftJoin('transporters', 'stock_outs.transporter_id', '=', 'transporters.id')
            ->leftJoin('warehouses as to_wh', 'stock_outs.to_warehouse_id', '=', 'to_wh.id')
            ->leftJoin('warehouse_rows', 'stock_out_items.warehouse_row_id', '=', 'warehouse_rows.id')
            ->leftJoin('stock_in_items', 'stock_out_items.stock_in_item_id', '=', 'stock_in_items.id')
            ->leftJoin('warehouse_rows as in_warehouse_rows', 'stock_in_items.warehouse_row_id', '=', 'in_warehouse_rows.id')
            ->select(
                'stock_out_items.id',
                'stock_out_items.stock_out_id as transaction_id',
                'stock_out_items.created_at',
                'stock_outs.source_type',
                DB::raw("'OUT' as direction"),
                'products.id as product_id',
                'products.item_code',
                'products.name as product_name',
                'product_categories.name as category_name',
                'uoms.name as uom_name',
                'packing_types.name as packing_name',
                'warehouses.id as warehouse_id',
                'warehouses.name as warehouse_name',
                'warehouse_rows.row_name as row_name',
                'in_warehouse_rows.row_name as in_row_name',
                'stock_in_items.pallet_start as in_pallet_start',
                'stock_out_items.stock_in_item_id',
                'stock_out_items.pallet_position',
                DB::raw('NULL as vendor_name'),
                'transporters.name as transporter_name',
                DB::raw('NULL as arrived_from_name'),
                'stock_outs.vehicle_no',
                'stock_outs.vehicle_size',
                'stock_outs.driver_name',
                'stock_outs.driver_mobile',
                'stock_outs.vehicle_in_time',
                'stock_outs.vehicle_out_time',
                DB::raw('NULL as inbound_invoice_no'),
                'stock_outs.dispatched_invoice_no as invoice_no',
                'stock_outs.shipment_no',
                DB::raw('NULL as sto_no'),
                'stock_outs.delivery_no',
                'stock_outs.picker',
                'stock_outs.shipment_type',
                'stock_out_items.sap_batch',
                'stock_out_items.vendor_batch',
                'stock_out_items.po_no',
                'stock_out_items.ibd_no',
                'stock_out_items.mfg_date',
                'stock_out_items.expiry_date',
                'stock_out_items.units_dispatch as units',
                'stock_out_items.pack_size_snapshot as pack_size',
                'stock_out_items.dispatch_quantity as quantity',
                DB::raw('0 as balance_quantity'),
                DB::raw('NULL as sound_stock'),
                DB::raw('NULL as block_stock'),
                DB::raw('NULL as hold_stock'),
                DB::raw('NULL as qc_status'),
                'stock_out_items.remarks as item_remarks',
                'stock_outs.remarks as general_remarks',
                'customers.name as customer_name',
                'to_wh.name as to_warehouse_name'
            );

        // Apply filters to outbound
        if ($request->filled('warehouse_id')) {
            $outboundQuery->where('stock_outs.warehouse_id', $request->warehouse_id);
        }
        if ($request->filled('product_id')) {
            $outboundQuery->where('stock_out_items.product_id', $request->product_id);
        }
        if ($request->filled('category_id')) {
            $outboundQuery->where('products.product_category_id', $request->category_id);
        }
        if ($request->filled('customer_id')) {
            $outboundQuery->where('stock_outs.customer_id', $request->customer_id);
        }
        if ($request->filled('date_from')) {
            $outboundQuery->whereDate('stock_out_items.created_at', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $outboundQuery->whereDate('stock_out_items.created_at', '<=', $request->date_to);
        }

        if ($request->filled('inbound_invoice') || $request->filled('record_id') || $request->filled('dispatch_no')) {
            $outboundHasFilter = $request->filled('dispatch_no');
            if ($outboundHasFilter) {
                $outboundQuery->whereIn('stock_outs.dispatched_invoice_no', (array)$request->dispatch_no);
            } else {
                $outboundQuery->whereRaw('1 = 0');
            }
        }
        if ($request->filled('search')) {
            $this->applyLedgerSearch($outboundQuery, $request->search, 'stock_out_items', 'stock_outs.dispatched_invoice_no');
        }

        // Only get outbound if not filtering specifically for inbound/expiry types
        // (outbound rows have no QC clearance or stock status, so skip them when those filters are used)
        if ((empty($selectedTypes) || count(array_diff($selectedTypes, ['opening', 'inbound', 'expired', 'near_expiry'])) > 0)
            && empty($qcClearanceFilter) && empty($stockStatusFilter)) {
            if (!empty($regularTypes)) {
                $outboundQuery->whereIn('stock_outs.source_type', $regularTypes);
            }
            $outboundData = $outboundQuery->get();
        } else {
            $outboundData = collect();
        }

        // Format warehouse_display for outbound entries using database pallet position or fallbacks
        if ($outboundData->isNotEmpty()) {
            foreach ($outboundData as $entry) {
                $effectiveRowName = !empty($entry->row_name) ? $entry->row_name : (!empty($entry->in_row_name) ? $entry->in_row_name : null);
                $effectivePalletPos = $entry->pallet_position !== null ? (int)$entry->pallet_position : ($entry->in_pallet_start !== null ? (int)$entry->in_pallet_start : 1);

                if (!empty($effectiveRowName) && $entry->warehouse_id) {
                    $rowKey = $entry->warehouse_id . '-' . $effectiveRowName;
                    $rowLetter = $rowLetterMap[$rowKey] ?? '';
                    if ($rowLetter) {
                        $whPrefix = \App\Models\Warehouse::getPrefix($entry->warehouse_id, $entry->warehouse_name, $effectiveRowName);
                        $psPadded = str_pad($effectivePalletPos, $rowDigitsMap[$rowKey] ?? 3, '0', STR_PAD_LEFT);
                        $entry->warehouse_display = "{$whPrefix}.{$rowLetter}{$psPadded}";
                    } else {
                        $parts = preg_split('/ to /i', $effectiveRowName);
                        $firstPallet = trim($parts[0]);
                        if (preg_match('/^(.*?)(\d+)$/', $firstPallet, $matches)) {
                            $prefix = $matches[1];
                            $startNum = (int)$matches[2];
                            $digits = strlen($matches[2]);
                            $actualNum = $startNum + ($effectivePalletPos - 1);
                            $entry->warehouse_display = $prefix . sprintf("%0{$digits}d", $actualNum);
                        } else {
                            $entry->warehouse_display = $firstPallet . ($effectivePalletPos > 1 ? ' - P' . $effectivePalletPos : '');
                        }
                    }
                }
            }
        }

        // Merge and sort by date
        $ledgerEntries = $inboundData->concat($outboundData)
            ->sortByDesc('created_at')
            ->values();

        // Filter: only products with positive current balance (or when filtering by expired/near_expiry type)
        if ($request->boolean('has_stock') || $hasExpiredType || $hasNearExpiryType) {
            $ledgerEntries = $ledgerEntries->filter(function ($entry) {
                return $entry->direction === 'IN' && $entry->balance_quantity > 0;
            });
        }

        // Helper: map source_type to label
        $srcLabel = fn($s) => match($s) {
            'opening' => 'Opening',
            'inbound' => 'Inbound',
            'sale'    => 'Sale',
            'transfer'=> 'Transfer',
            default   => strtoupper($s ?? '')
        };

        $filename = 'stock_ledger_report_' . date('Y-m-d_His') . '.csv';
        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
        ];

        $callback = function() use ($ledgerEntries, $srcLabel) {
            $file = fopen('php://output', 'w');
            
            // Header row Ã¢â‚¬â€ matches inbound export structure
            fputcsv($file, [
                'Date', 'Item Code', 'Product Name', 'Warehouse', 'Category', 'UOM',
                'IBD', 'PO', 'Vendor Batch', 'SAP Batch', 'Packing', 'Pack Size',
                'Units', 'Total Qty', 'MFG Date', 'Expiry Date',
                'Days in Warehouse', 'Balance Qty', 'Balance Unit', 'Pallets Used', 'Quality Check',
                'Sound', 'Blocked', 'Hold',
                'Entry ID', 'Source Type', 'Vendor', 'Arrived From', 'Transporter',
                'Inbound Invoice', 'Record ID', 'Dispatched Invoice', 'Shipment No', 'STO No',
                'Delivery No', 'Vehicle No', 'Vehicle Size', 'Driver Name', 'Driver Mobile',
                'Vehicle In Time', 'Vehicle Out Time', 'Picker', 'Shipment Type',
                'Warehouse Row', 'Item Remarks', 'General Remarks'
            ]);

            foreach ($ledgerEntries as $entry) {
                $isIn = $entry->direction === 'IN';
                $warehouseDisplay = !empty($entry->warehouse_display)
                    ? $entry->warehouse_display
                    : (!empty($entry->row_name) ? trim(preg_split('/ to /i', $entry->row_name)[0]) : ($entry->warehouse_name ?? '-'));
                $party = $isIn ? ($entry->vendor_name ?? '-') : ($entry->customer_name ?? $entry->to_warehouse_name ?? '-');
                $arrivedFrom = $isIn ? ($entry->arrived_from_name ?? '-') : ($entry->to_warehouse_name ?? '-');
                $pallets = $isIn ? ($entry->pallets_used ?? 0) : '-';
                $qc = $isIn ? ($entry->qc_status ?? '-') : '-';
                $sound = $isIn ? ($entry->sound_stock ? 'Yes' : 'No') : '-';
                $blocked = $isIn ? ($entry->block_stock ? 'Yes' : 'No') : '-';
                $hold = $isIn ? ($entry->hold_stock ? 'Yes' : 'No') : '-';
                $balance = $isIn ? ($entry->balance_quantity ?? 0) : '-';
                
                $balanceUnit = '-';
                if ($isIn) {
                    $packSize = (float)($entry->pack_size ?? 0);
                    $balanceQty = (float)($entry->balance_quantity ?? 0);
                    $balanceUnit = $packSize > 0 ? round($balanceQty / $packSize, 4) : 0;
                }

                $days = $entry->created_at ? now()->startOfDay()->diffInDays(\Carbon\Carbon::parse($entry->created_at)->startOfDay()) : '';

                fputcsv($file, [
                    \Carbon\Carbon::parse($entry->created_at)->format('d.m.Y h:i A'),
                    $entry->item_code ?? '',
                    $entry->product_name ?? '',
                    $warehouseDisplay,
                    $entry->category_name ?? '',
                    $entry->uom_name ?? '',
                    $entry->ibd_no ?? '',
                    $entry->po_no ?? '',
                    $entry->vendor_batch ?? '',
                    $entry->sap_batch ?? '',
                    $entry->packing_name ?? '',
                    $entry->pack_size ?? '',
                    $entry->units ?? 0,
                    $entry->quantity ?? 0,
                    $entry->mfg_date ?? '',
                    $entry->expiry_date ?? '',
                    $days,
                    $balance,
                    $balanceUnit,
                    $pallets,
                    $qc,
                    $sound,
                    $blocked,
                    $hold,
                    $entry->transaction_id ?? '',
                    $srcLabel($entry->source_type ?? $entry->direction),
                    $party,
                    $arrivedFrom,
                    $entry->transporter_name ?? '-',
                    $entry->inbound_invoice_no ?? '',
                    $entry->id ?? '',
                    $entry->invoice_no ?? '',
                    $entry->shipment_no ?? '-',
                    $entry->sto_no ?? '-',
                    $entry->delivery_no ?? '-',
                    $entry->vehicle_no ?? '',
                    $entry->vehicle_size ?? '',
                    $entry->driver_name ?? '',
                    $entry->driver_mobile ?? '',
                    $entry->vehicle_in_time ?? '',
                    $entry->vehicle_out_time ?? '',
                    $entry->picker ?? '',
                    $entry->shipment_type ?? '',
                    $entry->row_name ?? '',
                    $entry->item_remarks ?? '',
                    $entry->general_remarks ?? ''
                ]);
            }

            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    /**
     * Warehouse Capacity & Pallets Management Report
     */
    public function warehouseCapacity(Request $request)
    {
        // Get all active warehouses with their rows
        $warehouses = Warehouse::with(['rows'])->where('status', 1)->get();

        $reportData = [];

        foreach ($warehouses as $wh) {
            // Get total occupied pallets in this warehouse
            $whUsedPallets = \App\Models\StockInItem::countOccupiedPallets(
                \App\Models\StockInItem::with('product')
                    ->where('warehouse_id', $wh->id)
                    ->where('balance_quantity', '>', 0)
                    ->get()
            );

            // Get used pallets grouped by row
            $rowUsage = \App\Services\WarehouseRowFifo::usedPalletsPerRow($wh->id);

            $rowsData = [];
            $totalRowCapacity = 0;

            foreach ($wh->rows as $row) {
                $used = $rowUsage[$row->id] ?? 0;
                $capacity = $row->pallet_capacity ?? 0;
                $free = max(0, $capacity - $used);
                $percent = $capacity > 0 ? round(($used / $capacity) * 100) : 0;

                $totalRowCapacity += $capacity;

                $rowsData[] = [
                    'row_name' => $row->row_name,
                    'capacity' => $capacity,
                    'used' => $used,
                    'free' => $free,
                    'percent' => $percent,
                ];
            }

            // Unassigned pallets (pallets sitting in the warehouse but not assigned to any row)
            $assignedPallets = array_sum($rowUsage);
            $unassignedPallets = max(0, $whUsedPallets - $assignedPallets);

            // Calculate overall percentages
            $whCapacity = $wh->total_capacity ?: $totalRowCapacity; // Use explicit total capacity or sum of rows
            $whFree = max(0, $whCapacity - $whUsedPallets);
            $whPercent = $whCapacity > 0 ? round(($whUsedPallets / $whCapacity) * 100) : 0;

            $reportData[] = [
                'warehouse' => $wh,
                'total_capacity' => $whCapacity,
                'total_used' => $whUsedPallets,
                'total_free' => $whFree,
                'percent' => $whPercent,
                'unassigned' => $unassignedPallets,
                'rows' => $rowsData
            ];
        }

        return view('reports.warehouse_capacity', compact('reportData'));
    }

    /**
     * Build Cycle Count rows: all locations/pallets where stock was picked/dispatched,
     * showing current remaining balance (including 0 when fully emptied).
     */
    private function buildCycleCountRows(Request $request)
    {
        $activeGroupId = \App\Support\ActiveStockGroup::id();

        // Find stock_out_items matching date/warehouse/search/group filters
        $picksQuery = DB::table('stock_out_items')
            ->join('stock_in_items', 'stock_out_items.stock_in_item_id', '=', 'stock_in_items.id')
            ->join('products', 'stock_in_items.product_id', '=', 'products.id')
            ->join('warehouses', 'stock_in_items.warehouse_id', '=', 'warehouses.id')
            ->leftJoin('warehouse_rows', 'stock_in_items.warehouse_row_id', '=', 'warehouse_rows.id')
            ->whereNotNull('stock_out_items.stock_in_item_id')
            ->select(
                'stock_out_items.stock_in_item_id',
                'stock_out_items.pallet_position',
                DB::raw('SUM(stock_out_items.dispatch_quantity) as filtered_qty_out'),
                DB::raw('SUM(stock_out_items.units_dispatch) as filtered_units_out'),
                DB::raw('MAX(stock_out_items.created_at) as last_picked_at')
            )
            ->groupBy('stock_out_items.stock_in_item_id', 'stock_out_items.pallet_position');

        if ($activeGroupId) {
            $picksQuery->where('products.product_group_id', $activeGroupId);
        }
        if ($request->filled('warehouse_id')) {
            $picksQuery->where('stock_in_items.warehouse_id', $request->warehouse_id);
        }
        if ($request->filled('date_from')) {
            $picksQuery->whereDate('stock_out_items.created_at', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $picksQuery->whereDate('stock_out_items.created_at', '<=', $request->date_to);
        }
        if ($request->filled('search')) {
            $s = trim($request->search);
            $picksQuery->where(function ($q) use ($s) {
                $q->where('products.item_code', 'like', '%' . $s . '%')
                  ->orWhere('products.name', 'like', '%' . $s . '%')
                  ->orWhere('stock_in_items.vendor_batch', 'like', '%' . $s . '%')
                  ->orWhere('stock_in_items.sap_batch', 'like', '%' . $s . '%')
                  ->orWhere('warehouse_rows.row_name', 'like', '%' . $s . '%');
            });
        }

        $picks = $picksQuery->get();
        if ($picks->isEmpty()) {
            return collect();
        }

        $stockInItemIds = $picks->pluck('stock_in_item_id')->unique()->values();

        // Fetch full stock_in_items metadata
        $inItems = DB::table('stock_in_items')
            ->join('products', 'stock_in_items.product_id', '=', 'products.id')
            ->join('warehouses', 'stock_in_items.warehouse_id', '=', 'warehouses.id')
            ->leftJoin('warehouse_rows', 'stock_in_items.warehouse_row_id', '=', 'warehouse_rows.id')
            ->whereIn('stock_in_items.id', $stockInItemIds)
            ->select(
                'stock_in_items.id',
                'stock_in_items.product_id',
                'products.item_code',
                'products.name as product_name',
                'products.pack_size as product_pack_size',
                'products.cartons_per_pallet',
                'warehouses.id as warehouse_id',
                'warehouses.name as warehouse_name',
                'warehouse_rows.id as row_id',
                'warehouse_rows.row_name',
                'warehouse_rows.pallet_capacity',
                'stock_in_items.vendor_batch',
                'stock_in_items.sap_batch',
                'stock_in_items.mfg_date',
                'stock_in_items.expiry_date',
                'stock_in_items.pack_size_snapshot',
                'stock_in_items.units_received',
                'stock_in_items.pallets_used',
                'stock_in_items.pallet_start',
                'stock_in_items.total_quantity',
                'stock_in_items.balance_quantity'
            )
            ->get()
            ->keyBy('id');

        // All-time dispatches per (stock_in_item_id, pallet_position) for exact remaining calculation
        $allDispatches = DB::table('stock_out_items')
            ->whereIn('stock_in_item_id', $stockInItemIds)
            ->select(
                'stock_in_item_id',
                'pallet_position',
                DB::raw('SUM(dispatch_quantity) as qty_out'),
                DB::raw('SUM(units_dispatch) as units_out')
            )
            ->groupBy('stock_in_item_id', 'pallet_position')
            ->get()
            ->groupBy('stock_in_item_id');

        $allTransfers = DB::table('stock_transfers')
            ->whereIn('stock_in_item_id', $stockInItemIds)
            ->select('stock_in_item_id', DB::raw('SUM(quantity) as qty_trf'))
            ->groupBy('stock_in_item_id')
            ->pluck('qty_trf', 'stock_in_item_id');

        $rowLetterMap = \App\Models\WarehouseRow::getRowLetterMap();
        $rowDigitsMap = \App\Models\WarehouseRow::getRowDigitsMap();

        $picksByItem = $picks->groupBy('stock_in_item_id');
        $cycleRows = collect();

        foreach ($picksByItem as $itemId => $itemPicks) {
            $entry = $inItems->get($itemId);
            if (!$entry) {
                continue;
            }

            $packSize = (float) ($entry->pack_size_snapshot ?: ($entry->product_pack_size ?: 1));
            $totalUnits = (float) ($entry->units_received ?? 0);
            $totalQty = (float) ($entry->total_quantity ?? 0);
            $actualTotalBalance = (float) ($entry->balance_quantity ?? 0);

            $palletsUsed = (int) ($entry->pallets_used ?? 0);
            $palletStart = (int) ($entry->pallet_start ?? 1);

            if ($entry->warehouse_id && $entry->row_name && $palletsUsed > 0) {
                $mapKey = $entry->warehouse_id . '-' . $entry->row_name;
                $rowLetter = $rowLetterMap[$mapKey] ?? '';
                $whPrefix = \App\Models\Warehouse::getPrefix($entry->warehouse_id, $entry->warehouse_name, $entry->row_name);
                $palletCapacity = (int) ($entry->pallet_capacity ?? 0);
                $maxPerPallet = $entry->cartons_per_pallet ?? null;

                $palletEnd = $palletStart + $palletsUsed - 1;
                $numPallets = $palletEnd - $palletStart + 1;

                $itemAllDispatches = $allDispatches->get($itemId, collect());
                $transferOutTotal = (float) ($allTransfers->get($itemId) ?? 0);

                $remainingUnits = $totalUnits;
                $assignedQty = 0.0;
                $palletClones = [];

                for ($p = $palletStart; $p <= $palletEnd; $p++) {
                    $isLast = ($p === $palletEnd);
                    if ($maxPerPallet) {
                        $perPalletUnits = min($maxPerPallet, $remainingUnits);
                    } else {
                        $perPalletUnits = $numPallets > 0 ? $totalUnits / $numPallets : $totalUnits;
                    }
                    $ratio = $totalUnits > 0 ? $perPalletUnits / $totalUnits : 0;
                    $originalQty = $isLast ? max(0, $totalQty - $assignedQty) : round($ratio * $totalQty, 4);

                    $pDispatch = $itemAllDispatches->firstWhere('pallet_position', $p);
                    $qtyOut = $pDispatch ? (float) $pDispatch->qty_out : 0.0;

                    if ($transferOutTotal > 0) {
                        $canTake = min(max(0, $originalQty - $qtyOut), $transferOutTotal);
                        $qtyOut += $canTake;
                        $transferOutTotal -= $canTake;
                    }

                    $clone = (object) [
                        'pallet_pos' => $p,
                        'original_qty' => $originalQty,
                        'balance_quantity' => max(0, $originalQty - $qtyOut),
                    ];

                    $displayP = ($palletCapacity > 0 && $p > $palletCapacity) ? $palletCapacity : $p;
                    $psPadded = str_pad($displayP, $rowDigitsMap[$mapKey] ?? 3, '0', STR_PAD_LEFT);
                    $clone->location = $rowLetter ? "{$whPrefix}.{$rowLetter}{$psPadded}" : "{$entry->row_name} - P{$p}";

                    $remainingUnits = max(0, $remainingUnits - $perPalletUnits);
                    $assignedQty += $originalQty;
                    $palletClones[$p] = $clone;
                }

                // Reconcile per-pallet balances with actual stock_in_items.balance_quantity
                $this->reconcileLedgerPalletBalances(array_values($palletClones), $actualTotalBalance);

                // Determine which pallets were picked in the filtered window
                $pickedPositions = [];
                $hasNullPosition = false;
                $nullPickInfo = null;
                foreach ($itemPicks as $pk) {
                    if ($pk->pallet_position !== null && isset($palletClones[(int) $pk->pallet_position])) {
                        $pickedPositions[(int) $pk->pallet_position] = $pk;
                    } else {
                        $hasNullPosition = true;
                        $nullPickInfo = $pk;
                    }
                }

                if ($hasNullPosition && empty($pickedPositions)) {
                    // Legacy dispatch without explicit pallet_position: include all pallets of this item that lost stock
                    foreach ($palletClones as $p => $clone) {
                        if ($clone->balance_quantity < $clone->original_qty - 0.0001 || $actualTotalBalance <= 0.0001) {
                            $remQty = round((float) $clone->balance_quantity, 2);
                            $remUnits = $packSize > 0 ? (int) round($remQty / $packSize) : (int) round($remQty);
                            $dispQty = round(max(0, $clone->original_qty - $clone->balance_quantity), 2);
                            $dispUnits = $packSize > 0 ? (int) round($dispQty / $packSize) : (int) round($dispQty);

                            $cycleRows->push([
                                'product_id'       => $entry->product_id,
                                'item_code'        => $entry->item_code,
                                'description'      => $entry->product_name,
                                'warehouse_name'   => $entry->warehouse_name,
                                'location'         => $clone->location,
                                'vendor_batch'     => $entry->vendor_batch,
                                'mfg_date'         => $entry->mfg_date,
                                'expiry_date'      => $entry->expiry_date,
                                'dispatched_units' => $dispUnits,
                                'dispatched_qty'   => $dispQty,
                                'remaining_units'  => $remUnits,
                                'remaining_qty'    => $remQty,
                                'last_picked_at'   => $nullPickInfo->last_picked_at ?? null,
                            ]);
                        }
                    }
                } else {
                    foreach ($pickedPositions as $p => $pk) {
                        $clone = $palletClones[$p];
                        $remQty = round((float) $clone->balance_quantity, 2);
                        $remUnits = $packSize > 0 ? (int) round($remQty / $packSize) : (int) round($remQty);

                        $cycleRows->push([
                            'product_id'       => $entry->product_id,
                            'item_code'        => $entry->item_code,
                            'description'      => $entry->product_name,
                            'warehouse_name'   => $entry->warehouse_name,
                            'location'         => $clone->location,
                            'vendor_batch'     => $entry->vendor_batch,
                            'mfg_date'         => $entry->mfg_date,
                            'expiry_date'      => $entry->expiry_date,
                            'dispatched_units' => (int) round((float) $pk->filtered_units_out),
                            'dispatched_qty'   => round((float) $pk->filtered_qty_out, 2),
                            'remaining_units'  => $remUnits,
                            'remaining_qty'    => $remQty,
                            'last_picked_at'   => $pk->last_picked_at,
                        ]);
                    }
                }
            } else {
                // Non-palletized item
                $remQty = round(max(0, $actualTotalBalance), 2);
                $remUnits = $packSize > 0 ? (int) round($remQty / $packSize) : (int) round($remQty);
                $dispQty = round((float) $itemPicks->sum('filtered_qty_out'), 2);
                $dispUnits = (int) round((float) $itemPicks->sum('filtered_units_out'));

                $cycleRows->push([
                    'product_id'       => $entry->product_id,
                    'item_code'        => $entry->item_code,
                    'description'      => $entry->product_name,
                    'warehouse_name'   => $entry->warehouse_name,
                    'location'         => $entry->row_name ?: $entry->warehouse_name,
                    'vendor_batch'     => $entry->vendor_batch,
                    'mfg_date'         => $entry->mfg_date,
                    'expiry_date'      => $entry->expiry_date,
                    'dispatched_units' => $dispUnits,
                    'dispatched_qty'   => $dispQty,
                    'remaining_units'  => $remUnits,
                    'remaining_qty'    => $remQty,
                    'last_picked_at'   => $itemPicks->max('last_picked_at'),
                ]);
            }
        }

        return $cycleRows->sortBy([
            ['last_picked_at', 'desc'],
            ['location', 'asc'],
        ])->values();
    }

    /**
     * Cycle Count Report (screen)
     */
    public function cycleCount(Request $request)
    {
        $warehouses = \App\Models\Warehouse::orderBy('name')->get();
        $cycleRows = $this->buildCycleCountRows($request);

        $summary = [
            'total_locations'        => $cycleRows->count(),
            'total_products'         => $cycleRows->unique('product_id')->count(),
            'total_dispatched_units' => $cycleRows->sum('dispatched_units'),
            'total_remaining_units'  => $cycleRows->sum('remaining_units'),
            'zero_locations'         => $cycleRows->where('remaining_units', '<=', 0)->count(),
        ];

        return view('reports.cycle_count', compact('cycleRows', 'warehouses', 'summary'));
    }

    /**
     * Cycle Count Report (Excel Export)
     */
    public function cycleCountExport(Request $request)
    {
        $rows = $this->buildCycleCountRows($request);

        $filename = 'cycle_count_report_' . date('Y-m-d_His') . '.xls';
        $headers = [
            'Content-Type'        => 'application/vnd.ms-excel; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Pragma'              => 'no-cache',
            'Expires'             => '0',
        ];

        $callback = function () use ($rows) {
            $fmtDate = fn($d) => $d ? \Carbon\Carbon::parse($d)->format('d.m.Y') : '—';

            echo '<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:x="urn:schemas-microsoft-com:office:excel" xmlns="http://www.w3.org/TR/REC-html40">';
            echo '<head><meta http-equiv="Content-Type" content="text/html; charset=utf-8" />';
            echo '<style>
                table { border-collapse: collapse; font-family: Calibri, sans-serif; font-size: 11pt; }
                th { background-color: #1e293b; color: #ffffff; font-weight: bold; border: 1px solid #c0c0c0; padding: 6px; text-align: center; }
                td { border: 1px solid #e0e0e0; padding: 6px; }
                .txt { mso-number-format:"\@"; }
                .num-fmt { mso-number-format:"\#\,\#\#0\.00"; }
                .int-fmt { mso-number-format:"\#\,\#\#0"; }
                .zero { background-color: #fee2e2; color: #991b1b; font-weight: bold; }
            </style></head><body><table><thead><tr>';
            echo '<th>#</th><th>Item Code</th><th>Description</th><th>Warehouse</th><th>Location</th>';
            echo '<th>Vendor Batch</th><th>MFG Date</th><th>Expiry Date</th>';
            echo '<th>Dispatched Units</th><th>Quantity (Remaining Units)</th><th>Remaining Qty</th><th>Physical Count</th>';
            echo '</tr></thead><tbody>';

            foreach ($rows as $idx => $r) {
                $zClass = $r['remaining_units'] <= 0 ? ' zero' : '';
                echo '<tr>';
                echo '<td style="text-align:center;">' . ($idx + 1) . '</td>';
                echo '<td class="txt" style="text-align:center;">' . htmlspecialchars($r['item_code']) . '</td>';
                echo '<td>' . htmlspecialchars($r['description']) . '</td>';
                echo '<td>' . htmlspecialchars($r['warehouse_name']) . '</td>';
                echo '<td class="txt" style="text-align:center;">' . htmlspecialchars($r['location']) . '</td>';
                echo '<td class="txt" style="text-align:center;">' . htmlspecialchars($r['vendor_batch'] ?: '—') . '</td>';
                echo '<td style="text-align:center;">' . $fmtDate($r['mfg_date']) . '</td>';
                echo '<td style="text-align:center;">' . $fmtDate($r['expiry_date']) . '</td>';
                echo '<td class="int-fmt" style="text-align:right;">' . $r['dispatched_units'] . '</td>';
                echo '<td class="int-fmt' . $zClass . '" style="text-align:right;">' . $r['remaining_units'] . '</td>';
                echo '<td class="num-fmt' . $zClass . '" style="text-align:right;">' . $r['remaining_qty'] . '</td>';
                echo '<td></td>';
                echo '</tr>';
            }

            echo '</tbody></table></body></html>';
        };

        return response()->stream($callback, 200, $headers);
    }
}




