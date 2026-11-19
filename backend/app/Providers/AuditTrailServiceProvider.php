<?php

namespace App\Providers;

use App\Models\Product;
use App\Models\Restaurant;
use App\Models\Store;
use App\Models\Vendor;
use App\Observers\Audit\OutletHoursAuditObserver;
use App\Observers\Audit\ProductLifecycleAuditObserver;
use App\Observers\Audit\VendorBankDetailsAuditObserver;
use Illuminate\Support\ServiceProvider;

/**
 * Column-level audit trail for rows that change too often to log every
 * update: only vendor bank details, outlet operating hours and product
 * create/delete are recorded. Whole-row governance models (settings, zones,
 * delivery slots, coupons, ...) use the RecordsAuditTrail model trait instead.
 */
class AuditTrailServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Vendor::observe(VendorBankDetailsAuditObserver::class);
        Restaurant::observe(OutletHoursAuditObserver::class);
        Store::observe(OutletHoursAuditObserver::class);
        Product::observe(ProductLifecycleAuditObserver::class);
    }
}
