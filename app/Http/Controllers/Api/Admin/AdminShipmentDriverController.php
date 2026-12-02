<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order\OrderShipment;
use App\Models\User;
use App\Services\ShipmentGpsTrackingPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminShipmentDriverController extends Controller
{
    public function __construct(
        private readonly ShipmentGpsTrackingPolicy $trackingPolicy,
    ) {}

    public function assign(Request $request, int $shipmentId): JsonResponse
    {
        $validated = $request->validate([
            'driver_id' => ['present', 'nullable', 'integer', 'exists:users,id'],
        ]);
        $driverId = $validated['driver_id'] === null
            ? null
            : (int) $validated['driver_id'];

        if ($driverId !== null) {
            $driver = User::query()->where('is_active', true)->find($driverId);
            if (!$driver || !$this->hasActiveDriverRole($driver)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Le compte sélectionné n’est pas un livreur actif.',
                ], 422);
            }
        }

        $shipment = DB::transaction(function () use ($shipmentId, $driverId) {
            $shipment = OrderShipment::query()
                ->lockForUpdate()
                ->findOrFail($shipmentId);

            if ($driverId !== null
                && !$this->trackingPolicy->isAssignable((string) $shipment->status)) {
                abort(409, 'Un livreur ne peut être affecté qu’à un colis expédié et non clôturé.');
            }

            $currentDriverId = $shipment->delivery_driver_id === null
                ? null
                : (int) $shipment->delivery_driver_id;
            if ($currentDriverId === $driverId) {
                return $shipment;
            }

            $shipment->update([
                'delivery_driver_id' => $driverId,
                'gps_latitude' => null,
                'gps_longitude' => null,
                'gps_accuracy_meters' => null,
                'gps_captured_at' => null,
                'gps_received_at' => null,
                'gps_source' => null,
            ]);

            return $shipment->fresh();
        });

        return response()->json([
            'success' => true,
            'message' => $driverId === null
                ? 'Livreur retiré du colis.'
                : 'Livreur affecté au colis.',
            'data' => [
                'shipment_id' => $shipment->id,
                'driver_id' => $shipment->delivery_driver_id,
            ],
        ]);
    }

    private function hasActiveDriverRole(User $user): bool
    {
        return $user->roles()
            ->where('roles.name', 'delivery_driver')
            ->where('roles.is_active', true)
            ->exists();
    }
}
