<?php

namespace App\Services;

use DateTimeInterface;

class ShipmentGpsTrackingPolicy
{
    public function source(): string
    {
        return (string) config('delivery_tracking.source', 'shoppro_driver');
    }

    public function isCollectionActive(string $shipmentStatus): bool
    {
        return in_array(
            $shipmentStatus,
            config('delivery_tracking.active_statuses', ['out_for_delivery']),
            true,
        );
    }

    public function isAssignable(string $shipmentStatus): bool
    {
        return in_array(
            $shipmentStatus,
            config('delivery_tracking.assignable_statuses', [
                'shipped',
                'in_transit',
                'out_for_delivery',
            ]),
            true,
        );
    }

    public function canStartLastMile(string $shipmentStatus): bool
    {
        return in_array(
            $shipmentStatus,
            config('delivery_tracking.startable_statuses', ['shipped', 'in_transit']),
            true,
        );
    }

    public function isTerminal(string $shipmentStatus): bool
    {
        return in_array(
            $shipmentStatus,
            config('delivery_tracking.terminal_statuses', [
                'delivered',
                'cancelled',
                'failed',
                'returned',
            ]),
            true,
        );
    }

    public function isLocationFresh(?DateTimeInterface $capturedAt): bool
    {
        if ($capturedAt === null) {
            return false;
        }

        $ageInSeconds = now()->getTimestamp() - $capturedAt->getTimestamp();

        return $ageInSeconds >= 0
            && $ageInSeconds <= (int) config('delivery_tracking.freshness_seconds', 120);
    }

    public function shouldShowLiveMap(
        string $shipmentStatus,
        ?DateTimeInterface $capturedAt,
    ): bool {
        return $this->isCollectionActive($shipmentStatus)
            && !$this->isTerminal($shipmentStatus)
            && $this->isLocationFresh($capturedAt);
    }
}