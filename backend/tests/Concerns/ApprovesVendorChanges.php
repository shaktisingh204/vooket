<?php

namespace Tests\Concerns;

use App\Models\Role;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorChangeRequest;
use App\Services\VendorChangeRequestService;

/**
 * Vendor hours and bank-account changes wait for an admin. Tests that only
 * care about the applied result approve the vendor's pending change here.
 */
trait ApprovesVendorChanges
{
    protected function approvePendingVendorChange(Vendor $vendor, string $type = VendorChangeRequest::TYPE_OPENING_HOURS, ?User $admin = null): VendorChangeRequest
    {
        $pending = VendorChangeRequest::query()
            ->where('vendor_id', $vendor->id)
            ->where('type', $type)
            ->pending()
            ->latest('id')
            ->firstOrFail();

        return app(VendorChangeRequestService::class)->approve($pending, $admin ?? $this->changeApprover());
    }

    protected function changeApprover(): User
    {
        $admin = User::factory()->create(['user_type' => 'admin', 'is_active' => true]);
        $admin->roles()->sync([Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin', 'is_system' => true])->id]);

        return $admin;
    }
}
