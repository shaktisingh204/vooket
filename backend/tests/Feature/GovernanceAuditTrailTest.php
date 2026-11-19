<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\AuditLog;
use App\Models\Banner;
use App\Models\Coupon;
use App\Models\DeliveryPartner;
use App\Models\FeatureFlag;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\Role;
use App\Models\User;
use App\Models\Vendor;
use App\Services\ImpersonationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Settings, feature flags, coupons, banners, catalogue switches and KYC
 * downloads are recorded in the audit trail with the user who acted.
 */
class GovernanceAuditTrailTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_setting_change_records_the_admin_and_the_old_and_new_value(): void
    {
        $admin = $this->actingAsAdmin();
        $setting = AppSetting::create(['group' => 'general', 'key' => 'support_phone', 'label' => 'Support phone', 'value' => '111', 'type' => 'string']);

        $this->putJson("/api/v1/admin/app-settings/{$setting->id}", ['value' => '222'])->assertOk();

        $entry = $this->latestEntry('app_setting.updated', $setting->id);
        $this->assertSame($admin->id, $entry->user_id);
        $this->assertSame('super_admin', $entry->role);
        $this->assertSame(['value' => '111'], $entry->old_values);
        $this->assertSame(['value' => '222'], $entry->new_values);
    }

    public function test_a_credential_setting_is_audited_without_its_value(): void
    {
        $this->actingAsAdmin();
        $setting = AppSetting::create(['group' => 'mail', 'key' => 'smtp_password', 'label' => 'SMTP password', 'value' => 'old-secret', 'type' => 'string']);

        $this->putJson("/api/v1/admin/app-settings/{$setting->id}", ['value' => 'new-secret'])->assertOk();

        $entry = $this->latestEntry('app_setting.updated', $setting->id);
        $this->assertSame(['value' => '[redacted]'], $entry->old_values);
        $this->assertSame(['value' => '[redacted]'], $entry->new_values);
        $this->assertStringNotContainsString('secret', json_encode($entry->toArray()));
    }

    public function test_a_feature_flag_toggle_is_attributed_to_the_admin(): void
    {
        $admin = $this->actingAsAdmin();
        $flag = FeatureFlag::create(['key' => 'rides_enabled', 'name' => 'Rides', 'enabled' => true]);

        $this->postJson("/api/v1/admin/feature-flags/{$flag->id}/toggle")->assertOk();

        $entry = $this->latestEntry('feature_flag.updated', $flag->id);
        $this->assertSame($admin->id, $entry->user_id);
        $this->assertTrue((bool) $entry->old_values['enabled']);
        $this->assertFalse((bool) $entry->new_values['enabled']);
    }

    public function test_coupon_lifecycle_is_audited_but_redemption_counters_are_not(): void
    {
        $admin = $this->actingAsAdmin();

        $couponId = $this->postJson('/api/v1/admin/coupons', [
            'code' => 'SAVE50', 'name' => 'Save 50', 'type' => 'fixed', 'value' => 50,
        ])->assertSuccessful()->json('data.id');
        $this->putJson("/api/v1/admin/coupons/{$couponId}", ['value' => 75])->assertOk();
        Coupon::findOrFail($couponId)->increment('total_uses');
        $this->deleteJson("/api/v1/admin/coupons/{$couponId}")->assertOk();

        $actions = AuditLog::where('entity_type', Coupon::class)->where('entity_id', $couponId)->orderBy('id')->pluck('action')->all();
        $this->assertSame(['coupon.created', 'coupon.updated', 'coupon.deleted'], $actions);
        $this->assertSame([$admin->id], AuditLog::where('entity_type', Coupon::class)->distinct()->pluck('user_id')->all());
        $this->assertSame(['value' => '75'], array_map('strval', $this->latestEntry('coupon.updated', $couponId)->new_values));
    }

    public function test_a_banner_toggle_is_attributed_to_the_admin(): void
    {
        $admin = $this->actingAsAdmin();
        $banner = Banner::create(['title' => 'Diwali', 'image' => 'banners/diwali.png', 'is_active' => true]);

        $this->postJson("/api/v1/admin/banners/{$banner->id}/toggle")->assertOk();

        $entry = $this->latestEntry('banner.updated', $banner->id);
        $this->assertSame($admin->id, $entry->user_id);
        $this->assertFalse((bool) $entry->new_values['is_active']);
    }

    public function test_admin_catalogue_switches_are_attributed(): void
    {
        $admin = $this->actingAsAdmin();
        [$vendor, $restaurant] = $this->restaurantVendor();
        $product = $this->product($vendor);

        $this->postJson("/api/v1/admin/restaurants/{$restaurant->id}/toggle", ['field' => 'is_featured'])->assertOk();
        $this->postJson("/api/v1/admin/products/{$product->id}/toggle", ['field' => 'is_available'])->assertOk();

        $restaurantEntry = $this->latestEntry('catalog.restaurant.toggled', $restaurant->id);
        $this->assertSame($admin->id, $restaurantEntry->user_id);
        $this->assertSame(['is_featured' => true], $restaurantEntry->new_values);

        $productEntry = $this->latestEntry('catalog.product.toggled', $product->id);
        $this->assertSame($admin->id, $productEntry->user_id);
        $this->assertSame(['manual_available' => true], $productEntry->old_values);
        $this->assertSame(['manual_available' => false], $productEntry->new_values);
    }

    public function test_a_catalogue_toggle_made_while_impersonating_is_attributed_to_the_admin(): void
    {
        config(['impersonation.enabled' => true]);
        $admin = $this->makeAdmin();
        [$vendor] = $this->restaurantVendor();
        $product = $this->product($vendor);

        $handoff = app(ImpersonationService::class)->start($admin, $vendor, 'Fix menu');
        parse_str((string) parse_url($handoff['handoff_url'], PHP_URL_QUERY), $query);
        $token = app(ImpersonationService::class)->exchange($query['impersonation_code'])['token'];

        $this->withToken($token)
            ->postJson("/api/v1/vendor/products/{$product->id}/toggle-availability", ['available' => false])
            ->assertOk();

        $entry = $this->latestEntry('catalog.product.toggled', $product->id);
        $this->assertSame($admin->id, $entry->user_id);
        $this->assertSame($vendor->user_id, $entry->meta['on_behalf_of_user_id']);
        $this->assertTrue($entry->meta['impersonated']);
    }

    public function test_vendor_switches_from_the_edit_form_and_store_status_are_attributed(): void
    {
        [$vendor, $restaurant] = $this->restaurantVendor();
        $product = $this->product($vendor);
        Sanctum::actingAs($vendor->user, ['*']);

        $this->putJson("/api/v1/vendor/products/{$product->id}", ['name' => 'Paneer Tikka Masala', 'is_available' => true])->assertOk();
        $this->assertFalse(AuditLog::where('action', 'catalog.product.toggled')->where('entity_id', $product->id)->exists());

        $this->putJson("/api/v1/vendor/products/{$product->id}", ['is_available' => false, 'is_active' => false])->assertOk();

        $entry = $this->latestEntry('catalog.product.toggled', $product->id);
        $this->assertSame($vendor->user_id, $entry->user_id);
        $this->assertSame(['is_active' => true, 'manual_available' => true], $entry->old_values);
        $this->assertSame(['is_active' => false, 'manual_available' => false], $entry->new_values);

        $this->patchJson('/api/v1/vendor/status', ['is_open' => ! $restaurant->fresh()->is_open])->assertOk();

        $outletEntry = $this->latestEntry('catalog.outlet.toggled', $restaurant->id);
        $this->assertSame($vendor->user_id, $outletEntry->user_id);
        $this->assertSame(Restaurant::class, $outletEntry->entity_type);
    }

    public function test_kyc_downloads_are_logged_and_a_refused_attempt_is_flagged(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        $partner = DeliveryPartner::create([
            'user_id' => User::factory()->create(['user_type' => 'delivery_partner', 'is_active' => true])->id,
            'status' => 'approved',
            'service_type' => 'food',
        ]);
        $partner->user->roles()->attach(Role::firstOrCreate(['slug' => 'delivery_partner'], ['name' => 'Delivery Partner']));
        Sanctum::actingAs($partner->user, ['*']);
        $this->postJson('/api/v1/delivery-partner/documents', [
            'documents' => [['type' => 'aadhar', 'file' => UploadedFile::fake()->create('aadhaar.pdf', 100, 'application/pdf')]],
        ])->assertCreated();
        $url = "/api/v1/kyc-documents/delivery_partner/{$partner->id}/0";

        $intruder = User::factory()->create(['user_type' => 'customer', 'is_active' => true]);
        Sanctum::actingAs($intruder, ['*']);
        $this->getJson($url)->assertForbidden();

        $admin = $this->actingAsAdmin();
        $this->get($url)->assertOk();

        $refused = $this->latestEntry('kyc_document.download_denied', $partner->id);
        $this->assertSame($intruder->id, $refused->user_id);
        $this->assertSame('warning', $refused->level);

        $download = $this->latestEntry('kyc_document.downloaded', $partner->id);
        $this->assertSame($admin->id, $download->user_id);
        $this->assertSame(DeliveryPartner::class, $download->entity_type);
        $this->assertSame(0, $download->new_values['document']);
        $this->assertFalse($download->meta['self_access']);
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

    /**
     * @return array{0: Vendor, 1: Restaurant}
     */
    private function restaurantVendor(): array
    {
        $owner = User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);
        $owner->roles()->attach(Role::firstOrCreate(['slug' => 'vendor'], ['name' => 'Vendor']));

        $vendor = Vendor::create([
            'user_id' => $owner->id,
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

    private function product(Vendor $vendor): Product
    {
        return Product::create([
            'vendor_id' => $vendor->id,
            'restaurant_id' => $vendor->restaurants()->value('id'),
            'name' => 'Paneer Tikka',
            'slug' => 'paneer-tikka-'.Str::lower(Str::random(6)),
            'price' => 250,
            'type' => 'food',
            'is_active' => true,
            'is_available' => true,
        ]);
    }
}
