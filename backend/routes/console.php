<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('dispatch:requeue')->everyMinute()->withoutOverlapping();
Schedule::command('rides:dispatch-requeue')->everyMinute()->withoutOverlapping();
Schedule::command('grocery:activate-scheduled-orders')->everyMinute()->withoutOverlapping();
Schedule::command('food:release-scheduled-orders')->everyMinute()->withoutOverlapping();
Schedule::command('food:notify-opened-restaurants')->everyMinute()->withoutOverlapping();
Schedule::command('orders:expire-unpaid')->everyMinute()->withoutOverlapping();
Schedule::command('orders:expire-unaccepted')->everyMinute()->withoutOverlapping();
Schedule::command('payments:expire-stale')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('settlements:generate')->dailyAt('00:15')->withoutOverlapping();
Schedule::command('referrals:expire-vendor')->dailyAt('01:30')->withoutOverlapping();
Schedule::command('referrals:expire-fleet')->dailyAt('01:40')->withoutOverlapping();
Schedule::command('referrals:expire-customer')->dailyAt('01:50')->withoutOverlapping();
Schedule::command('zones:reopen-due-closures')->everyMinute()->withoutOverlapping();
// R4-7: auto-reroute attempt for orders the vendor has not accepted in time.
Schedule::command('vooket:reroute-stale-orders')->everyMinute()->withoutOverlapping();
