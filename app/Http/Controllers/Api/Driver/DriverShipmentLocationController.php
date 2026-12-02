<?php

namespace App\Http\Controllers\Api\Driver;

use App\Http\Controllers\Controller;
use App\Models\Order\OrderShipment;
use App\Models\User;
use App\Services\ShipmentGpsTrackingPolicy;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DriverShipmentLocationController extends Controller
{
    public function __construct(
        private readonly ShipmentGpsTrackingPolicy $trackingPolicy,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $driver = $this->activeDriver($request);
        if ($driver instanceof JsonResponse) {
            return $driver;
        }

        $statuses = array_values(array_unique(array_merge(
            config('delivery_tracking.assignable_statuses', ['shipped', 'in_transit']),
            config('delivery_tracking.active_statuses', ['out_for_delivery']),
        )));

        $shipments = OrderShipment::query()
            ->where('delivery_driver_id', $driver->id)
            ->whereIn('status', $statuses)
            ->with(['order.shippingAddress', 'items'])
            ->orderBy('updated_at')
            ->get()
            ->map(function (OrderShipment $shipment): array {
                $address = $shipment->order?->shippingAddress;

                return [
                    'shipment_id' => $shipment->id,
                    'status' => $shipment->status,
                    'order_number' => $shipment->order?->order_number,
                    'location_update_interval_seconds' => (int) config(
                        'delivery_tracking.driver_update_interval_seconds',
                        15,
                    ),
                    'maximum_accuracy_meters' => (int) config(
                        'delivery_tracking.maximum_accuracy_meters',
                        100,
                    ),
                    'destination' => $address ? [
                        'recipient_name' => $address->full_name,
                        'phone' => $address->phone,
                        'address' => $address->full_address,
                        'latitude' => $address->latitude,
                        'longitude' => $address->longitude,
                        'delivery_instructions' => $address->delivery_instructions,
                    ] : null,
                    'items' => $shipment->items
                        ->map(fn ($item): array => [
                            'name' => $item->product_name,
                            'quantity' => $item->quantity,
                        ])
                        ->values(),
                ];
            });

        return response()->json([
            'success' => true,
            'data' => $shipments,
        ]);
    }

    public function startDelivery(Request $request, int $shipmentId): JsonResponse
    {
        $driver = $this->activeDriver($request);
        if ($driver instanceof JsonResponse) {
            return $driver;
        }

        $shipment = DB::transaction(function () use ($driver, $shipmentId) {
            $shipment = OrderShipment::query()
                ->where('delivery_driver_id', $driver->id)
                ->lockForUpdate()
                ->find($shipmentId);

            if (!$shipment) {
                abort(404, 'Colis introuvable.');
            }

            if ((string) $shipment->status === 'out_for_delivery') {
                return $shipment;
            }

            if (!$this->trackingPolicy->canStartLastMile((string) $shipment->status)) {
                abort(409, 'Ce colis ne peut pas encore passer en cours de livraison.');
            }

            $shipment->update(['status' => 'out_for_delivery']);

            return $shipment->fresh();
        });

        return response()->json([
            'success' => true,
            'message' => 'La livraison du dernier kilomètre a commencé.',
            'data' => [
                'shipment_id' => $shipment->id,
                'status' => $shipment->status,
            ],
        ]);
    }

    public function store(Request $request, int $shipmentId): JsonResponse
    {
        $driver = $this->activeDriver($request);
        if ($driver instanceof JsonResponse) {
            return $driver;
        }

        $validated = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'accuracy_meters' => [
                'required',
                'numeric',
                'min:0',
                'max:' . config('delivery_tracking.maximum_accuracy_meters', 100),
            ],
            'captured_at' => ['required', 'date'],
        ]);
        $capturedAt = Carbon::parse($validated['captured_at']);

        $acceptedAt = now();
        $shipment = DB::transaction(function () use (
            $driver,
            $shipmentId,
            $validated,
            $capturedAt,
            $acceptedAt,
        ) {
            $shipment = OrderShipment::query()
                ->where('delivery_driver_id', $driver->id)
                ->lockForUpdate()
                ->find($shipmentId);

            if (!$shipment) {
                abort(404, 'Colis introuvable.');
            }

            if (!$this->trackingPolicy->isCollectionActive((string) $shipment->status)
                || $this->trackingPolicy->isTerminal((string) $shipment->status)) {
                abort(409, 'Le suivi GPS est actif uniquement pendant la livraison du dernier kilomètre.');
            }

            if (!$this->trackingPolicy->isLocationFresh($capturedAt)) {
                abort(422, 'La position GPS est trop ancienne ou son horodatage est invalide.');
            }

            if ($shipment->gps_captured_at !== null
                && $capturedAt->lessThanOrEqualTo($shipment->gps_captured_at)) {
                abort(409, 'Une position plus récente a déjà été enregistrée.');
            }

            $shipment->update([
                'gps_latitude' => $validated['latitude'],
                'gps_longitude' => $validated['longitude'],
                'gps_accuracy_meters' => $validated['accuracy_meters'],
                'gps_captured_at' => $capturedAt,
                'gps_received_at' => $acceptedAt,
                'gps_source' => $this->trackingPolicy->source(),
            ]);

            return $shipment;
        });

        return response()->json([
            'success' => true,
            'message' => 'Position GPS enregistrée.',
            'data' => [
                'shipment_id' => $shipment->id,
                'captured_at' => $shipment->gps_captured_at?->toIso8601String(),
                'received_at' => $shipment->gps_received_at?->toIso8601String(),
            ],
        ], 202);
    }

    public function stopSharing(Request $request, int $shipmentId): JsonResponse
    {
        $driver = $this->activeDriver($request);
        if ($driver instanceof JsonResponse) {
            return $driver;
        }

        DB::transaction(function () use ($driver, $shipmentId): void {
            $shipment = OrderShipment::query()
                ->where('delivery_driver_id', $driver->id)
                ->lockForUpdate()
                ->find($shipmentId);

            if (!$shipment) {
                abort(404, 'Colis introuvable.');
            }

            if (!$this->trackingPolicy->isCollectionActive((string) $shipment->status)) {
                abort(409, 'Le partage GPS n’est pas actif pour ce colis.');
            }

            $shipment->update([
                'gps_latitude' => null,
                'gps_longitude' => null,
                'gps_accuracy_meters' => null,
                'gps_captured_at' => null,
                'gps_received_at' => null,
                'gps_source' => null,
            ]);
        });

        return response()->json([
            'success' => true,
            'message' => 'Le partage GPS est arrêté.',
            'data' => ['shipment_id' => $shipmentId],
        ]);
    }

    private function activeDriver(Request $request): User|JsonResponse
    {
        $driver = $request->user();
        if (!($driver instanceof User)
            || !$driver->is_active
            || !$driver->roles()
            ->where('roles.name', 'delivery_driver')
            ->where('roles.is_active', true)
            ->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'Compte livreur inactif ou non autorisé.',
            ], 403);
        }

        return $driver;
    }
}
