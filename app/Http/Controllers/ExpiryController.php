<?php

namespace App\Http\Controllers;

use App\Models\StockInItem;
use Carbon\Carbon;
use Illuminate\Http\Request;

class ExpiryController extends Controller
{
    public function index(Request $request)
    {
        $today = Carbon::today();
        $thirtyDays = Carbon::today()->addMonths(3);
        $search = trim((string) $request->get('search', ''));

        $applySearch = function ($query) use ($search) {
            if ($search === '') {
                return $query;
            }
            return $query->where(function ($q) use ($search) {
                $q->where('vendor_batch', 'like', "%{$search}%")
                  ->orWhere('sap_batch', 'like', "%{$search}%")
                  ->orWhereHas('product', function ($pq) use ($search) {
                      $pq->where('name', 'like', "%{$search}%")
                         ->orWhere('item_code', 'like', "%{$search}%");
                  })
                  ->orWhereHas('warehouse', function ($wq) use ($search) {
                      $wq->where('name', 'like', "%{$search}%");
                  })
                  ->orWhereHas('stockIn.warehouse', function ($wq) use ($search) {
                      $wq->where('name', 'like', "%{$search}%");
                  });
            });
        };

        $expired = $applySearch(
            StockInItem::with(['product', 'warehouse', 'stockIn.warehouse'])
                ->where('balance_quantity', '>', 0)
                ->where('expiry_date', '<', $today)
        )->orderBy('expiry_date')->get();

        $expiring = $applySearch(
            StockInItem::with(['product', 'warehouse', 'stockIn.warehouse'])
                ->where('balance_quantity', '>', 0)
                ->where('expiry_date', '>=', $today)
                ->where('expiry_date', '<=', $thirtyDays)
        )->orderBy('expiry_date')->get();

        $countExpired = $expired->count();
        $countExpiring = $expiring->count();

        return view('expiry.index', compact('expired', 'expiring', 'countExpired', 'countExpiring', 'today', 'search'));
    }

    public function toggleSale(StockInItem $item)
    {
        $item->allow_expired_sale = !$item->allow_expired_sale;
        $item->save();

        $status = $item->allow_expired_sale ? 'allowed' : 'blocked';
        return back()->with('success', "Sale of expired stock {$status} for '{$item->product?->name}'.");
    }
}
