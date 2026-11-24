<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Live order tracking settings
    |--------------------------------------------------------------------------
    |
    | Controls the customer-facing live tracking endpoint, partner location
    | updates, freshness rules, and the realtime/polling contract.
    |
    */

    /**
     * Partner-location updates per minute allowed from the delivery partner
     * app (server-side throttle).
     */
    'location_updates_per_minute' => (int) env('TRACKING_LOCATION_UPDATES_PER_MINUTE', 30),

    /**
     * Ordering customer's live location for the admin live map. The customer
     * apps report it (foreground only, after the OS permission prompt) while
     * an order or ride is active; the map shows it only while it is fresher
     * than stale_after_minutes. Switch off with CUSTOMER_LIVE_LOCATION_ENABLED
     * if the client decides the delivery-address pin is enough.
     */
    'customer_live_location' => [
        'enabled' => (bool) env('CUSTOMER_LIVE_LOCATION_ENABLED', true),
        'updates_per_minute' => (int) env('CUSTOMER_LOCATION_UPDATES_PER_MINUTE', 6),
        'stale_after_minutes' => (int) env('CUSTOMER_LIVE_LOCATION_STALE_MINUTES', 15),
        // The assigned delivery partner / driver sees the customer's position
        // on their active job only while it is fresher than this.
        'assignee_stale_after_minutes' => (int) env('CUSTOMER_LIVE_LOCATION_ASSIGNEE_STALE_MINUTES', 10),
    ],

    /**
     * A partner location older than this many seconds is considered stale.
     * Stale partners are excluded from new dispatch and the customer UI must
     * surface "Location updating..." instead of pretending the position is
     * live.
     */
    'location_freshness_seconds' => (int) env('LOCATION_FRESHNESS_SECONDS', 30),

    /**
     * Minimum interval enforced between two accepted partner location pings
     * (seconds), measured from the server-accepted timestamp. Set to 0 to
     * disable the cooldown. The partner fleet app is expected to report every
     * ~10s, so a value around 3 protects the feed from sub-second floods.
     */
    'location_min_interval_seconds' => (int) env('PARTNER_LOCATION_MIN_INTERVAL_SECONDS', 3),

    /**
     * Partner location plausibility guard. A ping is rejected when reaching
     * it from the last accepted position would need a speed above
     * max_plausible_speed_kmh over the time elapsed since that position
     * (server clock), plus a fixed GPS-noise tolerance and the ping's own
     * reported accuracy. Because the allowance grows with elapsed time, a
     * partner who moved while offline is never locked out.
     */
    'max_plausible_speed_kmh' => (float) env('TRACKING_MAX_PLAUSIBLE_SPEED_KMH', 150),

    'location_jump_tolerance_km' => (float) env('TRACKING_LOCATION_JUMP_TOLERANCE_KM', 0.5),

    /**
     * After this many consecutive rejected pings that agree with each other
     * (within the tolerance), the new position is accepted as the partner's
     * real location (e.g. the previous fix was itself bad). 0 disables.
     */
    'location_reanchor_after_pings' => (int) env('TRACKING_LOCATION_REANCHOR_AFTER_PINGS', 3),

    /**
     * Minimum distance (metres) a partner must move for a tracking route /
     * ETA recalculation to be attempted at all (helps throttle route API
     * calls for marker-only movement).
     */
    'route_recalc_min_movement_m' => (float) env('TRACKING_ROUTE_RECALC_MIN_MOVEMENT_M', 150),

    /**
     * How often the backend may recompute a partner route/ETA from the map
     * provider (seconds). Marker-only updates never trigger a recalc.
     */
    'route_recalc_interval_seconds' => (int) env('TRACKING_ROUTE_RECALC_INTERVAL', 30),

    /**
     * Private broadcast channel prefix for order tracking events.
     */
    'channel_prefix' => env('TRACKING_CHANNEL_PREFIX', 'private-orders'),

    /**
     * Average travel speed (km/h) used for the simple ETA heuristic when no
     * provider route is available.
     */
    'eta_average_speed_kmh' => (float) env('TRACKING_ETA_AVERAGE_SPEED_KMH', 25),
];
