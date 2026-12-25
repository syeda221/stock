<?php

namespace App\Support;

use App\Models\ProductGroup;

class ActiveStockGroup
{
    public const SESSION_KEY = 'active_product_group_id';

    /**
     * Get the currently selected ProductGroup ID (RM / PM / FG), or null if All.
     */
    public static function id(): ?int
    {
        if (app()->runningInConsole() && !session()->has(self::SESSION_KEY)) {
            return null;
        }

        $val = session(self::SESSION_KEY);
        if ($val === null || $val === '' || (int) $val <= 0) {
            return null;
        }

        return (int) $val;
    }

    /**
     * Set or clear the active ProductGroup ID in session.
     */
    public static function set(?int $groupId): void
    {
        if ($groupId && $groupId > 0) {
            session([self::SESSION_KEY => $groupId]);
        } else {
            session()->forget(self::SESSION_KEY);
        }
    }

    /**
     * Get the currently active ProductGroup model (cached per request).
     */
    public static function current(): ?ProductGroup
    {
        $id = self::id();
        if (!$id) {
            return null;
        }

        return ProductGroup::find($id);
    }

    /**
     * Get all active ProductGroups for the switcher UI.
     */
    public static function all()
    {
        return ProductGroup::where('status', 1)->orderBy('name')->get();
    }

    /**
     * Apply product_group_id filter to any query builder that has a product_id column.
     */
    public static function scopeProductColumn($query, string $productIdColumn = 'product_id')
    {
        $groupId = self::id();
        if (!$groupId) {
            return $query;
        }

        return $query->whereIn($productIdColumn, function ($sub) use ($groupId) {
            $sub->select('id')
                ->from('products')
                ->where('product_group_id', $groupId);
        });
    }
}
