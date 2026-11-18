<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Unified distance / ETA estimation
    |--------------------------------------------------------------------------
    |
    | Every server-side distance and ETA (ride estimates, ride/order tracking,
    | dispatch offers, admin views) goes through App\Services\Maps\RouteEstimator.
    | When the Google maps provider is configured the routed Distance Matrix
    | result is used; otherwise the straight-line (haversine) distance is
    | multiplied by the road factor and converted to minutes with ONE average
    | speed so all surfaces agree.
    |
    */

    'average_speed_kmh' => (float) env('ROUTING_AVERAGE_SPEED_KMH', env('TRACKING_ETA_AVERAGE_SPEED_KMH', 25)),

    // Straight-line -> road distance multiplier used when no routing provider
    // is available (city grids typically 1.2–1.4).
    'road_factor' => (float) env('ROUTING_ROAD_FACTOR', 1.3),

    // Use the routing provider (Google Distance Matrix) when maps provider is google.
    'use_provider' => (bool) env('ROUTING_USE_PROVIDER', true),

    // How long a routed (provider) estimate is reused for the same rounded
    // origin/destination pair.
    'cache_ttl_seconds' => (int) env('ROUTING_CACHE_TTL_SECONDS', 180),
];
