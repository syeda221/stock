<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class StockOut extends Model
{
    protected static function booted()
    {
        static::addGlobalScope('active_product_group', function (Builder $builder) {
            $groupId = \App\Support\ActiveStockGroup::id();
            if ($groupId) {
                $table = $builder->getModel()->getTable();
                $builder->whereExists(function ($sub) use ($table, $groupId) {
                    $sub->select(\Illuminate\Support\Facades\DB::raw(1))
                        ->from('stock_out_items')
                        ->join('products', 'stock_out_items.product_id', '=', 'products.id')
                        ->whereColumn('stock_out_items.stock_out_id', $table . '.id')
                        ->where('products.product_group_id', $groupId);
                });
            }
        });
    }
    protected $fillable = [
        'user_id',
        'source_type',
        'shipment_type',

        'warehouse_id',
        'to_warehouse_id',
        'customer_id',
        'vendor_id',
        'transporter_id',

        'vehicle_no',
        'vehicle_size',
        'driver_name',
        'driver_mobile',
        'vehicle_in_time',
        'vehicle_out_time',

        'dispatched_invoice_no',
        'delivery_no',
        'shipment_no',
        'gatepass_no',
        'seal_no',
        'po_no',
        'sto_no',

        'dispatcher_sig',
        'picker',
        'remarks',
    ];

    protected $casts = [
        'vehicle_in_time' => 'datetime',
        'vehicle_out_time' => 'datetime',
    ];

    /* ================= RELATIONSHIPS ================= */

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function toWarehouse()
    {
        return $this->belongsTo(Warehouse::class, 'to_warehouse_id');
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function vendor()
    {
        return $this->belongsTo(Vendor::class);
    }

    public function transporter()
    {
        return $this->belongsTo(Transporter::class);
    }

    public function items()
    {
        return $this->hasMany(StockOutItem::class);
    }
}
