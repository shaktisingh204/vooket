<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Display timezone
    |--------------------------------------------------------------------------
    |
    | Reopen times are stored in UTC and formatted in this timezone for the
    | customer and vendor messages ("Expected back 25 Nov, 6:00 PM").
    |
    */

    'timezone' => env('ZONE_CLOSURE_TIMEZONE', 'Asia/Kolkata'),

    /*
    |--------------------------------------------------------------------------
    | Default preset reasons
    |--------------------------------------------------------------------------
    |
    | Used until an admin saves a custom list (app setting
    | `zone_closure_reasons`). "Other" is always offered.
    |
    */

    'default_reasons' => [
        ['code' => 'riot', 'label' => 'Riot / law & order'],
        ['code' => 'festival', 'label' => 'Festival'],
        ['code' => 'weather', 'label' => 'Weather / natural calamity'],
        ['code' => 'maintenance', 'label' => 'Maintenance'],
        ['code' => 'other', 'label' => 'Other'],
    ],

];
