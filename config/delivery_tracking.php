<?php

return [
    'source' => 'shoppro_driver',
    'active_statuses' => ['out_for_delivery'],
    'terminal_statuses' => ['delivered', 'cancelled', 'failed', 'returned'],
    'assignable_statuses' => ['shipped', 'in_transit', 'out_for_delivery'],
    'startable_statuses' => ['shipped', 'in_transit'],
    'freshness_seconds' => (int) env('DELIVERY_TRACKING_FRESHNESS_SECONDS', 120),
    'maximum_accuracy_meters' => (int) env('DELIVERY_TRACKING_MAX_ACCURACY_METERS', 100),
    'driver_update_interval_seconds' => (int) env('DELIVERY_TRACKING_DRIVER_UPDATE_SECONDS', 15),
    'customer_refresh_interval_seconds' => (int) env('DELIVERY_TRACKING_CUSTOMER_REFRESH_SECONDS', 30),
];