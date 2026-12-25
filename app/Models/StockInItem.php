<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class StockInItem extends Model
{
    protected static function booted()
    {
        static::addGlobalScope('active_product_group', function (Builder $builder) {
            \App\Support\ActiveStockGroup::scopeProductColumn(
                $builder,
                $builder->getModel()->getTable() . '.product_id'
            );
        });
    }
    protected $fillable = [
        'stock_in_id',
        'product_id',
        'warehouse_id',
        'warehouse_row_id',
        'sap_batch',
        'vendor_batch',
        'ibd_no',
        'po_no',
        'mfg_date',
        'expiry_date',
        'units_received',
        'pack_size_snapshot',
        'total_quantity',
        'balance_quantity',
        'use_pallets',
        'pallets_used',
        'pallet_start',
        'last_pallet_vacant',
        'sound_stock',
        'block_stock',
        'hold_stock',
        'allow_expired_sale',
        'quality_clearance',
        'qc_remarks',
        'remarks',
    ];

    protected $casts = [
        'mfg_date' => 'date',
        'expiry_date' => 'date',
        'units_received' => 'integer',
        'pack_size_snapshot' => 'decimal:4',
        'total_quantity' => 'decimal:4',
        'balance_quantity' => 'decimal:4',
        'use_pallets' => 'boolean',
        'pallets_used' => 'integer',
        'pallet_start' => 'integer',
        'last_pallet_vacant' => 'integer',
        'sound_stock' => 'boolean',
        'block_stock' => 'boolean',
        'hold_stock' => 'boolean',
        'allow_expired_sale' => 'boolean',
    ];

    public static function computeActivePallets($item): int
    {
        if (!$item || (float)($item->balance_quantity ?? 0) <= 0.0001) {
            return 0;
        }

        $maxPerPallet = $item->product?->cartons_per_pallet ?? null;

        if ($maxPerPallet && $maxPerPallet > 0 && $item->pallets_used > 0) {
            $packSize = $item->pack_size_snapshot > 0 ? $item->pack_size_snapshot : 1;
            $remainingCartons = (int) ceil($item->balance_quantity / $packSize);
            $computed = (int) ceil($remainingCartons / $maxPerPallet);
            return max(1, min($computed, $item->pallets_used));
        }

        return $item->pallets_used ?? 0;
    }

    /**
     * Build the occupied-pallet map (pallet_number => pallet data) for items that
     * belong to ONE warehouse row. Uses the exact same positioning logic as the
     * pallet detail view (getPalletBalances + pallet_start / cumulative offset),
     * so counts shown on warehouse/row cards always match the detail table.
     *
     * @param  iterable  $items  StockInItem collection for a single row
     * @return array<int, array>
     */
    public static function buildOccupiedPallets($items): array
    {
        $items = collect($items)->sort(function ($a, $b) {
            return [$a->pallet_start, $a->id] <=> [$b->pallet_start, $b->id];
        })->values();

        $occupied = [];
        $cumulativeOffset = 0;

        foreach ($items as $item) {
            $product = $item->product;
            $maxPerPallet = $product->cartons_per_pallet ?? null;

            $start = $item->pallet_start !== null
                ? $item->pallet_start
                : $cumulativeOffset + 1;

            $packSize = $item->pack_size_snapshot > 0 ? $item->pack_size_snapshot : 1;
            $maxPerPalletInUnits = $maxPerPallet ? $maxPerPallet * $packSize : null;
            $totalCapacityCheckInUnits = $maxPerPalletInUnits ? $item->pallets_used * $maxPerPalletInUnits : null;
            $itemIsOverCapacity = $totalCapacityCheckInUnits && $item->balance_quantity > $totalCapacityCheckInUnits;

            foreach ($item->getPalletBalances() as $idx => $qty) {
                if ($qty <= 0) continue;

                $i = $start + $idx;
                $cartonQtyDisplay = $maxPerPallet ? $qty / $packSize : $qty;

                $occupied[$i] = [
                    'pallet_number'    => $i,
                    'product_name'     => $product->name ?? '-',
                    'item_code'        => $product->item_code ?? '-',
                    'sap_batch'        => $item->sap_batch ?? '-',
                    'vendor_batch'     => $item->vendor_batch ?? '-',
                    'carton_qty'       => round($cartonQtyDisplay, 2),
                    'carton_capacity'  => $maxPerPallet,
                    'is_empty'         => false,
                    'is_over_capacity' => (bool) $itemIsOverCapacity,
                    'mfg_date'         => $item->mfg_date ? \Carbon\Carbon::parse($item->mfg_date)->format('d.m.Y') : '—',
                    'expiry_date'      => $item->expiry_date ? \Carbon\Carbon::parse($item->expiry_date)->format('d.m.Y') : '—',
                ];
            }

            $blockStart = $item->pallet_start !== null ? $item->pallet_start : $start;
            if ($item->pallets_used > 0) {
                $blockEnd = $blockStart + $item->pallets_used - 1;
                if ($blockEnd > $cumulativeOffset) {
                    $cumulativeOffset = $blockEnd;
                }
            }
        }

        return $occupied;
    }

    /**
     * Count pallets that actually hold stock for a set of items (any rows).
     * Items are grouped by row first so pallet numbers of different rows never
     * collide — the result matches what the pallet detail table shows as
     * "Occupied", fixing card vs. detail mismatches.
     *
     * @param  iterable  $items  StockInItem collection
     */
    public static function countOccupiedPallets($items): int
    {
        $total = 0;
        foreach (collect($items)->groupBy(fn ($i) => $i->warehouse_row_id) as $rowItems) {
            $total += count(self::buildOccupiedPallets($rowItems));
        }

        return $total;
    }

    public function getPalletBalances(): array
    {
        if ((float)($this->balance_quantity ?? 0) <= 0.0001) {
            return [];
        }

        $maxPerPallet = $this->product?->cartons_per_pallet ?? null;
        $active = self::computeActivePallets($this);

        if (!$maxPerPallet || $maxPerPallet <= 0 || $this->pallets_used <= 0) {
            $qtyPer = $active > 0 ? round($this->balance_quantity / $active, 4) : $this->balance_quantity;
            $arr = [];
            for ($i = 0; $i < $active; $i++) {
                $arr[$i] = $qtyPer;
            }
            return $arr;
        }

        $packSize = $this->pack_size_snapshot > 0 ? $this->pack_size_snapshot : 1;
        $maxPerPalletInUnits = $maxPerPallet * $packSize;
        
        $originalQty = round((float)$this->units_received * $packSize, 4);
        
        $pallets = [];
        $remainingOriginal = $originalQty;
        $originalPalletCount = (int) ceil($originalQty / $maxPerPalletInUnits);
        
        for ($i = 0; $i < $originalPalletCount; $i++) {
            $fill = min($maxPerPalletInUnits, $remainingOriginal);
            $pallets[$i] = $fill;
            $remainingOriginal -= $fill;
            if ($remainingOriginal <= 0) break;
        }
        
        $dispatchedQty = max(0, $originalQty - (float)$this->balance_quantity);
        $remainingToDrain = $dispatchedQty;
        
        foreach ($pallets as $i => $qty) {
            if ($remainingToDrain <= 0) break;
            $take = min($remainingToDrain, $qty);
            $pallets[$i] -= $take;
            $remainingToDrain -= $take;
        }
        
        $activePallets = [];
        foreach ($pallets as $i => $qty) {
            if ($qty > 0.0001) {
                $activePallets[$i] = $qty;
            }
        }
        
        return $activePallets;
    }

    public function getOriginalPallets(): array
    {
        $maxPerPallet = $this->product?->cartons_per_pallet ?? null;
        if (!$maxPerPallet || $maxPerPallet <= 0 || $this->pallets_used <= 0) {
            $qtyPerUnits = $this->pallets_used > 0 ? round($this->units_received / $this->pallets_used, 4) : $this->units_received;
            $qtyPerQty = $this->pallets_used > 0 ? round($this->total_quantity / $this->pallets_used, 4) : $this->total_quantity;
            $arr = [];
            for ($i = 0; $i < max(1, $this->pallets_used); $i++) {
                $arr[$i] = [
                    'units' => $qtyPerUnits,
                    'qty' => $qtyPerQty,
                ];
            }
            return $arr;
        }

        $packSize = $this->pack_size_snapshot > 0 ? $this->pack_size_snapshot : 1;
        $maxPerPalletInUnits = $maxPerPallet * $packSize;
        
        $originalQty = round((float)$this->units_received * $packSize, 4);
        
        $pallets = [];
        $remainingOriginal = $originalQty;
        $originalPalletCount = (int) ceil($originalQty / $maxPerPalletInUnits);
        
        for ($i = 0; $i < $originalPalletCount; $i++) {
            $fillQty = min($maxPerPalletInUnits, $remainingOriginal);
            $fillUnits = $fillQty / $packSize;
            $pallets[$i] = [
                'units' => $fillUnits,
                'qty' => $fillQty,
            ];
            $remainingOriginal -= $fillQty;
            if ($remainingOriginal <= 0) break;
        }
        
        return $pallets;
    }

    public function getPalletName($offsetIndex)
    {
        $row = $this->warehouseRow;
        if (!$row || !$this->pallet_start) {
            return $row ? $row->row_name : '-';
        }

        $rowName   = $row->row_name;
        $capacity  = (int) ($row->pallet_capacity ?? 999);

        // Parse range format: "A001 to A010"
        $parts = preg_split('/ to /i', $rowName);
        $firstPallet = $parts[0];
        $maxNum = null;

        // Try to get max number from the end range (e.g. "A010" → 10)
        if (isset($parts[1]) && preg_match('/(\d+)$/', $parts[1], $endMatch)) {
            $maxNum = (int) $endMatch[1];
        }

        if (preg_match('/^(.*?)(\d+)$/', $firstPallet, $matches)) {
            $prefix   = $matches[1];
            $startNum = (int) $matches[2];
            $digits   = strlen($matches[2]);

            // Cap: actual pallet number must not exceed defined range end or capacity
            $rawNum  = $startNum + $this->pallet_start - 1 + $offsetIndex;
            $maxAllowed = $maxNum ?? ($startNum + $capacity - 1);
            $actualNum  = min($rawNum, $maxAllowed);

            return $prefix . sprintf("%0{$digits}d", $actualNum);
        }

        return $rowName . ' - P' . ($this->pallet_start + $offsetIndex);
    }

    public function stockIn()
    {
        return $this->belongsTo(StockIn::class);
    }
    public function getPalletRangeDisplayAttribute()
    {
        $row = $this->warehouseRow;
        $units = (int)$this->units_received;
        $pallets = $this->pallets_used ?: ($this->product && $this->product->cartons_per_pallet > 0
            ? ceil($units / $this->product->cartons_per_pallet) : 0);

        if (!$row || !$this->pallet_start || $pallets <= 0) {
            return $row ? $row->row_name : '—';
        }

        $firstPallet = $this->getPalletName(0);
        if ($pallets > 1) {
            $lastPallet = $this->getPalletName($pallets - 1);
            return $firstPallet . ' to ' . $lastPallet;
        }

        return $firstPallet;
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function row()
    {
        return $this->belongsTo(WarehouseRow::class, 'warehouse_row_id');
    }

    public function warehouseRow()
    {
        return $this->belongsTo(WarehouseRow::class, 'warehouse_row_id');
    }
}
