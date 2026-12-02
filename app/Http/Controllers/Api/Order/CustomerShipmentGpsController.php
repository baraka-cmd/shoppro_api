<?php

namespace App\Http\Controllers\Api\Order;

use App\Http\Controllers\Controller;
use App\Models\Order\Order;
use App\Models\Order\OrderShipment;
use App\Services\ShipmentGpsTrackingPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CustomerShipmentGpsController extends Controller
{
    public function __construct(
        private readonly ShipmentGpsTrackingPolicy $trackingPolicy,
    ) {}

    public function show(
        Request $request,
        int $orderId,
        int $shipmentId,
    ): JsonResponse {
        $order = Order::query()
            ->with('shippingAddress')
            ->where('user_id', $request->user()->id)
            ->find($orderId);

        if (!$order) {
            return $this->notFound('Commande introuvable.');
        }

        $shipment = OrderShipment::query()
            ->where('order_id', $order->id)
            ->find($shipmentId);

        if (!$shipment) {
            return $this->notFound('Colis introuvable dans cette commande.');
        }

        $status = (string) $shipment->status;
        $fresh = $this->trackingPolicy->isLocationFresh($shipment->gps_captured_at);
        $hasCoordinates = $shipment->gps_latitude !== null
            && $shipment->gps_longitude !== null;

        if ($this->trackingPolicy->isTerminal($status)) {
            $gpsState = 'terminal';
        } elseif (!$this->trackingPolicy->isCollectionActive($status)) {
            $gpsState = 'unavailable';
        } elseif (!$hasCoordinates) {
            $gpsState = 'unavailable';
        } elseif (!$fresh) {
            $gpsState = 'stale';
        } else {
            $gpsState = 'live';
        }
        $live = $gpsState === 'live';

        $destination = null;
        $address = $order->shippingAddress;
        if ($address
            && $address->latitude !== null
            && $address->longitude !== null) {
            $destination = [
                'latitude' => (float) $address->latitude,
                'longitude' => (float) $address->longitude,
                'label' => $address->full_address,
            ];
        }

        $location = null;
        if ($live
            && $shipment->gps_latitude !== null
            && $shipment->gps_longitude !== null) {
            $location = [
                'latitude' => (float) $shipment->gps_latitude,
                'longitude' => (float) $shipment->gps_longitude,
                'accuracy_meters' => $shipment->gps_accuracy_meters === null
                    ? null
                    : (float) $shipment->gps_accuracy_meters,
                'captured_at' => $shipment->gps_captured_at?->toIso8601String(),
                'received_at' => $shipment->gps_received_at?->toIso8601String(),
                'source' => $shipment->gps_source,
            ];
        }

        return response()->json([
            'success' => true,
            'data' => [
                'shipment_id' => $shipment->id,
                'status' => $status,
                'gps_state' => $gpsState,
                'gps_available' => $gpsState === 'live',
                'location' => $location,
                'destination' => $destination,
                'captured_at' => $live
                    ? $shipment->gps_captured_at?->toIso8601String()
                    : null,
                'refresh_interval_seconds' => (int) config(
                    'delivery_tracking.customer_refresh_interval_seconds',
                    30,
                ),
                'estimated_delivery_at' => $shipment->estimated_delivery_at?->toIso8601String(),
            ],
        ]);
    }

    private function notFound(string $message): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
        ], 404);
    }
}
