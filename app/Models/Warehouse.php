<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Warehouse extends Model
{
    protected $fillable = [
        'name',
        'city',
        'location',
        'capacity_mode',
        'manual_capacity',
        'total_capacity',
        'status',
    ];

    public function rows()
    {
        return $this->hasMany(WarehouseRow::class);
    }

    public function stockInItems()
    {
        return $this->hasMany(StockInItem::class);
    }

    /**
     * Get 2-digit warehouse code prefix (e.g. W01, W02, W03) based on warehouse name, or row name, or ID.
     */
    public static function getPrefix($warehouseId, $warehouseName = null, $rowName = null): string
    {
        if (!empty($warehouseName) && preg_match('/(\d+)/', $warehouseName, $wm)) {
            return 'W' . str_pad($wm[1], 2, '0', STR_PAD_LEFT);
        }

        if (!empty($rowName) && preg_match('/^(W\d+)/i', $rowName, $wm)) {
            return strtoupper($wm[1]);
        }

        if (!empty($warehouseId)) {
            static $whCache = [];
            if (!array_key_exists($warehouseId, $whCache)) {
                $whCache[$warehouseId] = self::where('id', $warehouseId)->value('name');
            }
            if (!empty($whCache[$warehouseId]) && preg_match('/(\d+)/', $whCache[$warehouseId], $wm)) {
                return 'W' . str_pad($wm[1], 2, '0', STR_PAD_LEFT);
            }
            return 'W' . str_pad((int) $warehouseId, 2, '0', STR_PAD_LEFT);
        }

        return 'W01';
    }

    public function getPrefixAttribute(): string
    {
        return self::getPrefix($this->id, $this->name);
    }

    /**
     * Resolve a Warehouse model instance by name, code, or common aliases (e.g. 'WH.01', 'warehouse 1', 'WH-02').
     *
     * @param string|null $input
     * @param iterable|null $activeWarehouses
     * @return self|null
     */
    public static function resolveByNameOrAlias(?string $input, $activeWarehouses = null): ?self
    {
        if (empty($input)) {
            return null;
        }

        $raw = strtolower(trim($input));
        $warehouses = $activeWarehouses ?: self::where('status', 1)->get();

        // 1. Direct exact match (case-insensitive, trimmed)
        foreach ($warehouses as $w) {
            if (strtolower(trim($w->name)) === $raw) {
                return $w;
            }
        }

        // 2. Normalized alphanumeric match (stripping punctuation, spaces, dots, dashes)
        $cleanInput = preg_replace('/[^a-z0-9]/', '', $raw);
        foreach ($warehouses as $w) {
            $cleanWh = preg_replace('/[^a-z0-9]/', '', strtolower($w->name));
            if ($cleanInput === $cleanWh) {
                return $w;
            }
            // Normalize "warehouse" to "wh" and vice versa
            $whVariant = preg_replace('/^warehouse/', 'wh', $cleanWh);
            $inputVariant = preg_replace('/^warehouse/', 'wh', $cleanInput);
            if ($cleanInput === $whVariant || $inputVariant === $cleanWh || $inputVariant === $whVariant) {
                return $w;
            }
        }

        // 3. Numeric suffix matching (e.g. WH.01, WH 1, Warehouse 01 -> matches warehouse with number 1)
        if (preg_match('/(?:wh|warehouse|w)?\.?\s*-?\s*0*(\d+)/i', $raw, $m)) {
            $inputNum = (int) $m[1];
            foreach ($warehouses as $w) {
                if (preg_match('/(?:wh|warehouse|w)?\.?\s*-?\s*0*(\d+)/i', $w->name, $wm)) {
                    if ((int) $wm[1] === $inputNum && !str_contains(strtolower($w->name), 'cdc')) {
                        return $w;
                    }
                }
            }
        }

        return null;
    }
}
