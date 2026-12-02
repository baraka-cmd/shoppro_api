<?php

namespace App\Models\Order;

use App\Models\Seller\SellerProfile;
use App\Models\User;
use App\Services\ShipmentGpsTrackingPolicy;
use Illuminate\Database\Eloquent\Model;

class OrderShipment extends Model
{
    protected $table = 'order_shipments';

    protected $fillable = [
        'order_id',
        'fulfillment_type',
        'seller_id',
        'delivery_driver_id',
        'shipping_method',
        'shipping_fee',
        'status',
        'carrier',
        'tracking_number',
        'tracking_url',
        'estimated_delivery_at',
        'shipped_at',
        'delivered_at',
        'gps_latitude',
        'gps_longitude',
        'gps_accuracy_meters',
        'gps_captured_at',
        'gps_received_at',
        'gps_source',
    ];

    protected $hidden = [
        'delivery_driver_id',
        'gps_latitude',
        'gps_longitude',
        'gps_accuracy_meters',
        'gps_captured_at',
        'gps_received_at',
        'gps_source',
    ];

    protected $casts = [
        'shipping_fee' => 'float',
        'estimated_delivery_at' => 'datetime',
        'shipped_at' => 'datetime',
        'delivered_at' => 'datetime',
        'gps_latitude' => 'float',
        'gps_longitude' => 'float',
        'gps_accuracy_meters' => 'float',
        'gps_captured_at' => 'datetime',
        'gps_received_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::saving(function (OrderShipment $shipment): void {
            if (!$shipment->isDirty('status')) {
                return;
            }

            $policy = app(ShipmentGpsTrackingPolicy::class);
            if ($policy->isTerminal((string) $shipment->status)
                || $shipment->status === 'out_for_delivery') {
                $shipment->clearGpsLocation();
            }
        });
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function sellerProfile()
    {
        return $this->hasOne(SellerProfile::class, 'user_id', 'seller_id');
    }

    public function deliveryDriver()
    {
        return $this->belongsTo(User::class, 'delivery_driver_id');
    }

    public function items()
    {
        return $this->hasMany(OrderItem::class, 'order_shipment_id');
    }

    private function clearGpsLocation(): void
    {
        $this->gps_latitude = null;
        $this->gps_longitude = null;
        $this->gps_accuracy_meters = null;
        $this->gps_captured_at = null;
        $this->gps_received_at = null;
        $this->gps_source = null;
    }
}
