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

    'night' => [
        'multiplier' => (float) env('RIDE_NIGHT_FARE_MULTIPLIER', 1.0),
        'start' => env('RIDE_NIGHT_FARE_START', '23:00'),
        'end' => env('RIDE_NIGHT_FARE_END', '05:00'),
    ],
];
