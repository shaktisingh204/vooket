<?php

use App\Providers\AppServiceProvider;
use App\Providers\AuditTrailServiceProvider;
use App\Providers\EventServiceProvider;
use App\Providers\GoLiveServiceProvider;
use App\Providers\NotificationServiceProvider;
use App\Providers\RealtimeServiceProvider;
use App\Providers\SuperAppServiceProvider;

return [
    AppServiceProvider::class,
    NotificationServiceProvider::class,
    SuperAppServiceProvider::class,
    RealtimeServiceProvider::class,
    GoLiveServiceProvider::class,
    AuditTrailServiceProvider::class,
    EventServiceProvider::class,
];
