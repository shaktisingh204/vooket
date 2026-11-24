<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Category;
use App\Models\DeliverySlot;
use App\Models\District;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\Role;
use App\Models\State;
use App\Models\Store;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorChangeRequest;
use App\Models\Zone;
use App\Services\ImpersonationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\ApprovesVendorChanges;
use Tests\TestCase;

/**
 * Zone changes, vendor bank details, operating hours, delivery slots and
 * product create/delete are written to the audit trail with who acted, when,
 * and the before/after values.
 */
class AuditTrailCoverageTest extends TestCase
{
    use ApprovesVendorChanges, RefreshDatabase;

    public function test_zone_create_edit_toggle_and_delete_are_attributed_to_the_admin(): void
    {
        $admin = $this->actingAsAdmin();

        $zoneId = $this->postJson('/api/v1/admin/zones', ['name' => 'Balasore', 'code' => 'BLS', 'radius_km' => 8])
            ->assertCreated()
            ->json('data.id');
        $this->putJson("/api/v1/admin/zones/{$zoneId}", ['name' => 'Balasore Town', 'radius_km' => 12])->assertOk();
        $this->postJson("/api/v1/admin/zones/{$zoneId}/toggle")->assertOk();
        $this->deleteJson("/api/v1/admin/zones/{$zoneId}")->assertOk();

        $entries = AuditLog::where('entity_type', Zone::class)->where('entity_id', $zoneId)->orderBy('id')->get();

        $this->assertSame(['zone.created', 'zone.updated', 'zone.updated', 'zone.deleted'], $entries->pluck('action')->all());
        $this->assertSame([$admin->id], $entries->pluck('user_id')->unique()->values()->all());
        $this->assertNotNull($entries->first()->created_at);

        $this->assertSame('Balasore', $entries[0]->new_values['name']);
        $this->assertSame('Balasore', $entries[1]->old_values['name']);
        $this->assertSame('Balasore Town', $entries[1]->new_values['name']);
        $this->assertArrayNotHasKey('updated_by', $entries[1]->new_values);

        $this->assertTrue((bool) $entries[2]->old_values['is_active']);
        $this->assertFalse((bool) $entries[2]->new_values['is_active']);

        $this->assertSame('warning', $entries[3]->level);
        $this->assertSame('Balasore Town', $entries[3]->old_values['name']);
    }

    public function test_district_create_and_rename_are_attributed_to_the_admin(): void
    {
        $admin = $this->actingAsAdmin();
        $state = State::factory()->create();

        $districtId = $this->postJson('/api/v1/admin/geo/districts', ['state_id' => $state->id, 'name' => 'Khordha'])
            ->assertCreated()
            ->json('data.id');
        $this->putJson("/api/v1/admin/geo/districts/{$districtId}", ['name' => 'Khurda'])->assertOk();

        $entries = AuditLog::where('entity_type', District::class)->where('entity_id', $districtId)->orderBy('id')->get();

        $this->assertSame(['district.created', 'district.updated'], $entries->pluck('action')->all());
        $this->assertSame([$admin->id], $entries->pluck('user_id')->unique()->values()->all());
        $this->assertSame('Khordha', $entries[1]->old_values['name']);
        $this->assertSame('Khurda', $entries[1]->new_values['name']);
    }

    public function test_a_rejected_zone_edit_writes_no_audit_entry(): void
    {
        $this->actingAsAdmin();
        $zone = Zone::create(['name' => 'Cuttack', 'code' => 'CTC', 'is_active' => true]);
        $before = AuditLog::count();

        $this->putJson("/api/v1/admin/zones/{$zone->id}", ['name' => ''])->assertStatus(422);
        $this->putJson("/api/v1/admin/zones/{$zone->id}", ['name' => 'Cuttack'])->assertOk();

        $this->assertSame($before, AuditLog::count(), 'A failed or no-op edit must not add audit noise.');
    }

    public function test_vendor_bank_detail_changes_are_audited_with_masked_values(): void
    {
        [$vendor] = $this->restaurantVendor();
        $vendor->update(['bank_account_name' => 'Old Name', 'bank_account_number' => '111122223333', 'bank_ifsc' => 'SBIN0001111', 'bank_name' => 'SBI']);
        $before = AuditLog::where('action', 'vendor.bank_details.updated')->count();
        Sanctum::actingAs($vendor->user, ['*']);

        $this->putJson('/api/v1/vendor/profile/bank', [
            'bank_account_name' => 'New Name',
            'bank_account_number' => '999988887777',
            'bank_account_number_confirmation' => '999988887777',
            'bank_ifsc' => 'HDFC0002222',
            'bank_name' => 'HDFC Bank',
        ])->assertOk();

        // A changed account waits for an admin; the approving admin is recorded.
        $this->assertSame($before, AuditLog::where('action', 'vendor.bank_details.updated')->count());
        $admin = $this->makeAdmin();
        Sanctum::actingAs($admin, ['*']);
        $requestId = VendorChangeRequest::where('vendor_id', $vendor->id)->value('id');
        $this->postJson("/api/v1/admin/vendor-change-requests/{$requestId}/approve")->assertOk();

        $entry = $this->latestEntry('vendor.bank_details.updated', $vendor->id);
        $this->assertSame($admin->id, $entry->user_id);
        $this->assertSame('warning', $entry->level);
        $this->assertSame('••••••••3333', $entry->old_values['bank_account_number']);
        $this->assertSame('••••••••7777', $entry->new_values['bank_account_number']);
        $this->assertSame('SBIN•••••••', $entry->old_values['bank_ifsc']);
        $this->assertSame('HDFC•••••••', $entry->new_values['bank_ifsc']);
        $this->assertSame('Old Name', $entry->old_values['bank_account_name']);
        $this->assertSame('New Name', $entry->new_values['bank_account_name']);

        $stored = json_encode(AuditLog::whereIn('entity_type', [Vendor::class, VendorChangeRequest::class])->get()->toArray());
        $this->assertStringNotContainsString('999988887777', (string) $stored);
        $this->assertStringNotContainsString('111122223333', (string) $stored);
        $this->assertStringNotContainsString('HDFC0002222', (string) $stored);
    }

    public function test_resaving_identical_bank_details_or_other_profile_fields_is_not_logged_as_a_bank_change(): void
    {
        [$vendor] = $this->restaurantVendor();
        $vendor->update(['bank_account_name' => 'Same', 'bank_account_number' => '123456789012', 'bank_ifsc' => 'SBIN0001111', 'bank_name' => 'SBI']);
        $before = AuditLog::where('action', 'vendor.bank_details.updated')->count();
        Sanctum::actingAs($vendor->user, ['*']);

        $this->putJson('/api/v1/vendor/profile/bank', [
            'bank_account_name' => 'Same',
            'bank_account_number' => '123456789012',
            'bank_account_number_confirmation' => '123456789012',
            'bank_ifsc' => 'SBIN0001111',
            'bank_name' => 'SBI',
        ])->assertOk();
        $this->putJson('/api/v1/vendor/profile', ['owner_name' => 'Somebody Else'])->assertOk();

        $this->assertSame($before, AuditLog::where('action', 'vendor.bank_details.updated')->count());
    }

    public function test_a_rejected_bank_change_is_not_saved_or_logged(): void
    {
        [$vendor] = $this->restaurantVendor();
        Sanctum::actingAs($vendor->user, ['*']);

        $this->putJson('/api/v1/vendor/profile/bank', [
            'bank_account_name' => 'Attacker',
            'bank_account_number' => '999988887777',
            'bank_account_number_confirmation' => '000000000000',
            'bank_ifsc' => 'HDFC0002222',
            'bank_name' => 'HDFC Bank',
        ])->assertStatus(422);

        $this->assertFalse(AuditLog::where('action', 'vendor.bank_details.updated')->exists());
    }

    public function test_a_bank_change_made_while_impersonating_is_attributed_to_the_admin(): void
    {
        config(['impersonation.enabled' => true]);
        $admin = $this->makeAdmin();
        [$vendor] = $this->restaurantVendor();

        $handoff = app(ImpersonationService::class)->start($admin, $vendor, 'Fix payout account');
        parse_str((string) parse_url($handoff['handoff_url'], PHP_URL_QUERY), $query);
        $token = app(ImpersonationService::class)->exchange($query['impersonation_code'])['token'];

        $this->withToken($token)->putJson('/api/v1/vendor/profile/bank', [
            'bank_account_name' => 'Kitchen LLP',
            'bank_account_number' => '555566667777',
            'bank_account_number_confirmation' => '555566667777',
            'bank_ifsc' => 'ICIC0003333',
            'bank_name' => 'ICICI',
        ])->assertOk();

        $entry = $this->latestEntry('vendor.bank_details.updated', $vendor->id);
        $this->assertSame($admin->id, $entry->user_id);
        $this->assertSame($vendor->user_id, $entry->meta['on_behalf_of_user_id']);
        $this->assertTrue($entry->meta['impersonated']);
    }

    public function test_operating_hours_changes_record_the_old_and_new_schedule(): void
    {
        [$vendor, $restaurant] = $this->restaurantVendor();
        Sanctum::actingAs($vendor->user, ['*']);

        $admin = $this->makeAdmin();
        $hours = collect(range(0, 6))->map(fn (int $day) => ['day' => $day, 'open' => '09:00', 'close' => '21:00'])->all();
        $this->putJson('/api/v1/vendor/hours', ['hours' => $hours])->assertOk();
        $this->approvePendingVendorChange($vendor, admin: $admin);

        $hours[0] = ['day' => 0, 'closed' => true];
        $this->putJson('/api/v1/vendor/hours', ['hours' => $hours])->assertOk();
        Sanctum::actingAs($admin, ['*']);
        $this->approvePendingVendorChange($vendor, admin: $admin);
        Sanctum::actingAs($vendor->user, ['*']);

        $entries = AuditLog::where('action', 'catalog.outlet.hours_updated')->where('entity_id', $restaurant->id)->orderBy('id')->get();
        $this->assertCount(2, $entries);
        $this->assertSame(Restaurant::class, $entries[1]->entity_type);
        $this->assertSame($admin->id, $entries[1]->user_id, 'Hours change when the admin approves them');
        $this->assertSame($vendor->id, $entries[1]->meta['vendor_id']);

        $sunday = fn (?array $schedule) => collect($schedule ?? [])->firstWhere('day', 0);
        $this->assertFalse((bool) ($sunday($entries[1]->old_values['opening_hours'])['closed'] ?? false));
        $this->assertTrue((bool) $sunday($entries[1]->new_values['opening_hours'])['closed']);

        // Saving the same schedule again is not a change.
        $this->putJson('/api/v1/vendor/hours', ['hours' => $hours])->assertOk();
        $this->assertSame(2, AuditLog::where('action', 'catalog.outlet.hours_updated')->where('entity_id', $restaurant->id)->count());
    }

    public function test_delivery_slot_changes_are_audited_but_bookings_are_not(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-28 04:00:00', 'UTC'));
        [$vendor, $store] = $this->groceryVendor();
        Sanctum::actingAs($vendor->user, ['*']);

        $slotId = $this->postJson('/api/v1/vendor/delivery-slots', [
            'store_id' => $store->id,
            'slot_date' => '2026-10-01',
            'start_time' => '08:00',
            'end_time' => '10:00',
            'max_orders' => 10,
        ])->assertCreated()->json('data.id');

        $this->putJson("/api/v1/vendor/delivery-slots/{$slotId}", ['max_orders' => 25])->assertOk();
        DeliverySlot::findOrFail($slotId)->increment('booked_orders');
        $this->deleteJson("/api/v1/vendor/delivery-slots/{$slotId}")->assertStatus(422);
        DeliverySlot::findOrFail($slotId)->decrement('booked_orders');
        $this->deleteJson("/api/v1/vendor/delivery-slots/{$slotId}")->assertOk();

        $entries = AuditLog::where('entity_type', DeliverySlot::class)->where('entity_id', $slotId)->orderBy('id')->get();
        $this->assertSame(['delivery_slot.created', 'delivery_slot.updated', 'delivery_slot.deleted'], $entries->pluck('action')->all());
        $this->assertSame([$vendor->user_id], $entries->pluck('user_id')->unique()->values()->all());
        $this->assertSame(10, (int) $entries[1]->old_values['max_orders']);
        $this->assertSame(25, (int) $entries[1]->new_values['max_orders']);

        Carbon::setTestNow();
    }

    public function test_product_create_and_delete_are_attributed_and_other_vendors_cannot_trigger_them(): void
    {
        [$vendor] = $this->restaurantVendor();
        $category = Category::factory()->create(['type' => 'food']);
        Sanctum::actingAs($vendor->user, ['*']);

        $productId = $this->postJson('/api/v1/vendor/products', [
            'category_id' => $category->id,
            'name' => 'Masala Dosa',
            'price' => 120,
        ])->assertCreated()->json('data.id');

        $created = $this->latestEntry('catalog.product.created', $productId);
        $this->assertSame($vendor->user_id, $created->user_id);
        $this->assertSame('Masala Dosa', $created->new_values['name']);
        $this->assertSame($vendor->id, (int) $created->new_values['vendor_id']);

        // Another vendor can neither delete the product nor produce an entry.
        [$intruder] = $this->restaurantVendor();
        Sanctum::actingAs($intruder->user, ['*']);
        $this->deleteJson("/api/v1/vendor/products/{$productId}")->assertNotFound();
        $this->assertFalse(AuditLog::where('action', 'catalog.product.deleted')->where('entity_id', $productId)->exists());

        Sanctum::actingAs($vendor->user, ['*']);
        $this->deleteJson("/api/v1/vendor/products/{$productId}")->assertOk();

        $deleted = $this->latestEntry('catalog.product.deleted', $productId);
        $this->assertSame($vendor->user_id, $deleted->user_id);
        $this->assertSame('warning', $deleted->level);
        $this->assertSame('Masala Dosa', $deleted->old_values['name']);
        $this->assertFalse($deleted->meta['permanent']);
    }

    public function test_routine_product_edits_do_not_flood_the_trail(): void
    {
        [$vendor] = $this->restaurantVendor();
        $product = Product::create([
            'vendor_id' => $vendor->id,
            'name' => 'Idli',
            'slug' => 'idli-'.Str::lower(Str::random(6)),
            'price' => 60,
            'type' => 'food',
            'is_active' => true,
        ]);

        $product->update(['price' => 65]);

        $this->assertSame(
            ['catalog.product.created'],
            AuditLog::where('entity_type', Product::class)->where('entity_id', $product->id)->pluck('action')->all()
        );
    }

    private function latestEntry(string $action, int $entityId): AuditLog
    {
        return AuditLog::where('action', $action)->where('entity_id', $entityId)->latest('id')->firstOrFail();
    }

    private function makeAdmin(): User
    {
        $admin = User::factory()->create(['user_type' => 'super_admin', 'is_active' => true]);
        $admin->roles()->sync([Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin', 'is_system' => true])->id]);

        return $admin;
    }

    private function actingAsAdmin(): User
    {
        $admin = $this->makeAdmin();
        Sanctum::actingAs($admin, ['*']);

        return $admin;
    }

    private function vendorUser(): User
    {
        $owner = User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);
        $owner->roles()->attach(Role::firstOrCreate(['slug' => 'vendor'], ['name' => 'Vendor']));

        return $owner;
    }

    /**
     * @return array{0: Vendor, 1: Restaurant}
     */
    private function restaurantVendor(): array
    {
        $vendor = Vendor::create([
            'user_id' => $this->vendorUser()->id,
            'business_name' => 'Audit Kitchen',
            'owner_name' => 'Owner',
            'phone' => '98'.random_int(10000000, 99999999),
            'vendor_type' => 'restaurant',
            'status' => 'approved',
            'is_active' => true,
        ]);
        $restaurant = Restaurant::create(['vendor_id' => $vendor->id, 'name' => 'Audit Kitchen', 'slug' => 'audit-kitchen-'.Str::lower(Str::random(6))]);

        return [$vendor, $restaurant];
    }

    /**
     * @return array{0: Vendor, 1: Store}
     */
    private function groceryVendor(): array
    {
        $vendor = Vendor::create([
            'user_id' => $this->vendorUser()->id,
            'business_name' => 'Audit Mart',
            'owner_name' => 'Owner',
            'phone' => '97'.random_int(10000000, 99999999),
            'vendor_type' => 'grocery',
            'status' => 'approved',
            'is_active' => true,
        ]);
        $store = Store::create([
            'vendor_id' => $vendor->id,
            'name' => 'Audit Mart',
            'slug' => 'audit-mart-'.Str::lower(Str::random(6)),
            'latitude' => 21.49,
            'longitude' => 86.93,
            'is_open' => true,
            'is_active' => true,
            'supports_scheduled_delivery' => true,
        ]);

        return [$vendor, $store];
    }
}
