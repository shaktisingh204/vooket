<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Ride dispatch settings
    |--------------------------------------------------------------------------
    |
    | Controls how ride offers are pushed to drivers once a customer books a
    | ride. Offers are created sequentially: the nearest eligible driver
    | receives a "pending" offer while the remaining candidates are queued as
    | "sent" and promoted one-by-one as each active offer is declined or
    | expires.
    |
    */

    /**
     * How long an active ride offer stays valid before it is auto-expired.
     * Expired offers are promoted lazily when the customer or driver polls,
     * and by the "rides:dispatch-requeue" scheduled command.
     */
    'offer_timeout_seconds' => (int) env('RIDE_OFFER_TIMEOUT', 45),

    /**
     * Search radius around the pickup point used when ranking candidate
     * drivers for a ride.
     */
    'initial_radius_km' => (float) env('RIDE_INITIAL_RADIUS_KM', 4),

    /**
     * Hard ceiling distance for a driver to be considered a candidate.
     */
    'max_radius_km' => (float) env('RIDE_MAX_RADIUS_KM', 10),

    /**
     * Maximum number of drivers to create offers for per ride.
     */
    'max_candidates' => (int) env('RIDE_MAX_CANDIDATES', 8),

    /**
     * Minimum gap between automatic re-dispatch attempts for unassigned
     * rides, used by the "rides:dispatch-requeue" scheduled command.
     */
    'requeue_interval_seconds' => (int) env('RIDE_REQUEUE_INTERVAL', 180),

    /**
     * A scheduled ride is only offered to drivers this many minutes before
     * its scheduled pickup time; "rides:dispatch-requeue" dispatches it then.
     */
    'scheduled_dispatch_lead_minutes' => (int) env('RIDE_SCHEDULED_DISPATCH_LEAD_MINUTES', 15),

    /**
     * If set, drivers whose location is older than this many minutes are
     * excluded. Set to null to accept any driver with coordinates.
     */
    'location_freshness_minutes' => env('RIDE_LOCATION_FRESHNESS_MINUTES') !== null
        ? (int) env('RIDE_LOCATION_FRESHNESS_MINUTES')
        : null,

    /**
     * Minimum gap between two stored driver location fixes. Updates arriving
     * sooner are acknowledged but ignored (the route is also rate limited).
     */
    'location_min_interval_seconds' => (int) env('RIDE_LOCATION_MIN_INTERVAL_SECONDS', 3),

    /**
     * A driver may mark "arrived" only from a location fix no older than
     * arrival_location_max_age_seconds and within arrival_radius_meters of
     * the pickup point. Arrival ends the customer's free cancellation window.
     */
    'arrival_radius_meters' => (int) env('RIDE_ARRIVAL_RADIUS_METERS', 250),

    'arrival_location_max_age_seconds' => (int) env('RIDE_ARRIVAL_LOCATION_MAX_AGE_SECONDS', 120),

    /**
     * Grace period after a driver accepts during which the customer may
     * cancel for free. After it elapses, or once the driver has arrived at
     * the pickup, the vehicle type's fare-rule cancellation_fee applies.
     */
    'cancellation_free_window_seconds' => (int) env('RIDE_CANCELLATION_FREE_WINDOW_SECONDS', 120),

    /**
     * ISO-4217 code returned on fare estimates and previews. §11.3: the
     * platform launches in a single currency, so this is fixed to INR and is
     * no longer read from the environment.
     */
    'currency' => 'INR',
];
