<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Ride fare modifiers
    |--------------------------------------------------------------------------
    |
    | Night fare defaults. A fare rule may override these through its meta
    | (night_fare_multiplier, night_start, night_end). A multiplier of 1.0
    | disables night fares. Peak-hour surge comes from the peak_periods table.
    |
    */

    /*
    | Wall-clock timezone that peak periods, night-fare windows and the
    | day-of-week check are evaluated in. Admins enter these windows in local
    | business time, while the app itself runs in UTC.
    */
    'timezone' => env('RIDE_FARE_TIMEZONE', 'Asia/Kolkata'),

    'night' => [
        'multiplier' => (float) env('RIDE_NIGHT_FARE_MULTIPLIER', 1.0),
        'start' => env('RIDE_NIGHT_FARE_START', '23:00'),
        'end' => env('RIDE_NIGHT_FARE_END', '05:00'),
    ],
];
