<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Working-day timezone
    |--------------------------------------------------------------------------
    |
    | Staff activity, daily work reports and productivity reports group work
    | by calendar day in this timezone, so a shift that runs late in the
    | evening is not split across two UTC days.
    |
    */

    'timezone' => env('STAFF_TIMEZONE', 'Asia/Kolkata'),

    /*
    |--------------------------------------------------------------------------
    | Presence heartbeat
    |--------------------------------------------------------------------------
    |
    | The admin panel sends a heartbeat (POST /admin/me/heartbeat) while a
    | staff member has it open and visible, naming the screen they are on.
    | The time between two heartbeats is credited to the screen of the
    | earlier one, but never more than `idle_gap_seconds`: a longer gap means
    | the panel was closed or idle and starts a new session. A staff member
    | counts as online while their last heartbeat is within
    | `online_window_seconds`.
    |
    */

    'heartbeat_interval_seconds' => (int) env('STAFF_HEARTBEAT_INTERVAL', 60),

    'idle_gap_seconds' => (int) env('STAFF_IDLE_GAP_SECONDS', 180),

    'online_window_seconds' => (int) env('STAFF_ONLINE_WINDOW_SECONDS', 180),

    /*
    |--------------------------------------------------------------------------
    | Default departments
    |--------------------------------------------------------------------------
    |
    | Seeded once by the staff activity migration; admins manage the list
    | from the admin panel afterwards.
    |
    */

    'default_departments' => ['Operations', 'Support', 'Finance', 'Catalog', 'Marketing'],

];
