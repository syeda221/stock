<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class StockIn extends Model
{
    protected static function booted()
    {
        static::addGlobalScope('active_product_group', function (Builder $builder) {
            $groupId = \App\Support\ActiveStockGroup::id();
            if ($groupId) {
                $table = $builder->getModel()->getTable();
                $builder->whereExists(function ($sub) use ($table, $groupId) {
                    $sub->select(\Illuminate\Support\Facades\DB::raw(1))
                        ->from('stock_in_items')
                        ->join('products', 'stock_in_items.product_id', '=', 'products.id')
                        ->whereColumn('stock_in_items.stock_in_id', $table . '.id')
                        ->where('products.product_group_id', $groupId);
                });
            }
        });
    }
    protected $fillable = [
        'user_id',
        'source_type',
        'warehouse_id',
        'inbound_invoice_no',
        'gatepass_no',
        'seal_no',
        'vendor_id',
        'arrived_from_id',
        'transporter_id',
        'po_no',
        'ibd_no',
        'shipment_no',
        'sto_no',
        'vehicle_no',
        'vehicle_size',
        'vehicle_in_time',
        'vehicle_out_time',
        'driver_name',
        'driver_mobile',
        'delivery_no',
        'dispatched_invoice_no',
        'dispatcher_sig',
        'picker',
        'shipment_type',
        'remarks',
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

    public function vendor()
    {
        return $this->belongsTo(Vendor::class);
    }

    public function transporter()
    {
        return $this->belongsTo(Transporter::class);
    }

    public function arrivedFrom()
    {
        return $this->belongsTo(ArrivedFrom::class);
    }

    public function items()
    {
        return $this->hasMany(StockInItem::class);
    }
}
