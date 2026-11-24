<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Restaurant;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorDocument;
use App\Services\WeeklyOperatingHours;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\ApprovesVendorChanges;
use Tests\TestCase;

class VendorOperationsTest extends TestCase
{
    use ApprovesVendorChanges, RefreshDatabase;

    private function makeVendor(string $type = 'restaurant', string $status = 'approved'): Vendor
    {
        $user = User::factory()->create(['user_type' => 'vendor']);
        $user->roles()->attach(Role::firstOrCreate(['slug' => 'vendor'], ['name' => 'Vendor']));

        $vendor = Vendor::create([
            'user_id' => $user->id,
            'business_name' => 'Fresh '.Str::random(5),
            'owner_name' => 'Owner',
            'email' => Str::random(6).'@example.com',
            'phone' => '9898989898',
            'vendor_type' => $type,
            'status' => $status,
            'commission_rate' => 10,
            'is_active' => true,
        ]);
        $vendor->ensureOutlet();

        return $vendor;
    }

    public function test_approved_vendor_can_toggle_store_open_and_closed(): void
    {
        $vendor = $this->makeVendor('grocery');
        Sanctum::actingAs($vendor->user, ['*']);

        $this->patchJson('/api/v1/vendor/status', ['is_open' => true])
            ->assertOk()->assertJsonPath('data.is_open', true);
        $this->assertTrue((bool) Store::where('vendor_id', $vendor->id)->value('is_open'));

        $this->patchJson('/api/v1/vendor/status', ['is_open' => false])->assertOk();
        $this->assertFalse((bool) Store::where('vendor_id', $vendor->id)->value('is_open'));
        $this->getJson('/api/v1/vendor/status')->assertOk()->assertJsonPath('data.is_open', false);
    }

    public function test_unapproved_vendor_cannot_write_outside_profile(): void
    {
        $vendor = $this->makeVendor('restaurant', 'pending');
        Sanctum::actingAs($vendor->user, ['*']);

        $this->patchJson('/api/v1/vendor/status', ['is_open' => true])->assertForbidden();
        $this->putJson('/api/v1/vendor/hours', ['hours' => [['day' => 1, 'open' => '09:00', 'close' => '21:00']]])->assertForbidden();
        $this->postJson('/api/v1/vendor/products', ['name' => 'X'])->assertForbidden();
        $this->postJson('/api/v1/vendor/payouts', ['amount' => 10])->assertForbidden();

        // Profile / application maintenance and reads stay available.
        $this->putJson('/api/v1/vendor/profile', ['phone' => '9123456789', 'email' => 'contact@shop.test'])->assertOk();
        $this->assertSame('9123456789', $vendor->fresh()->phone);
        $this->assertSame('contact@shop.test', $vendor->fresh()->email);
        $this->getJson('/api/v1/vendor/me')->assertOk();
        $this->assertFalse((bool) Restaurant::where('vendor_id', $vendor->id)->value('is_open'));
    }

    public function test_hours_round_trip_for_grocery_and_restaurant(): void
    {
        foreach (['grocery', 'restaurant'] as $type) {
            $vendor = $this->makeVendor($type);
            Sanctum::actingAs($vendor->user, ['*']);

            $this->getJson('/api/v1/vendor/hours')->assertOk()->assertJsonCount(7, 'data.hours');

            $this->putJson('/api/v1/vendor/hours', ['hours' => [
                ['day' => 1, 'open' => '08:00', 'close' => '20:00', 'closed' => false],
                ['day' => 0, 'closed' => true],
                ['day' => 5, 'open' => '18:00', 'close' => '02:00'],
            ]])->assertOk()->assertJsonCount(7, 'data.hours')->assertJsonPath('data.pending_change.status', 'pending');
            $this->approvePendingVendorChange($vendor);

            $hours = $this->getJson('/api/v1/vendor/hours')->json('data.hours');
            $this->assertSame(['day' => 1, 'open' => '08:00', 'close' => '20:00', 'closed' => false, 'slots' => [['open' => '08:00', 'close' => '20:00']]], $hours[1]);
            $this->assertTrue($hours[0]['closed']);
            $this->assertTrue($hours[3]['closed'], 'Days not sent are closed');
        }
    }

    public function test_hours_validation_rejects_bad_payloads(): void
    {
        $vendor = $this->makeVendor('grocery');
        Sanctum::actingAs($vendor->user, ['*']);

        $this->putJson('/api/v1/vendor/hours', ['hours' => [['day' => 9, 'open' => '08:00', 'close' => '20:00']]])->assertStatus(422);
        $this->putJson('/api/v1/vendor/hours', ['hours' => [['day' => 1, 'open' => '25:00', 'close' => '20:00']]])->assertStatus(422);
        $this->putJson('/api/v1/vendor/hours', ['hours' => [['day' => 1, 'open' => '08:00', 'close' => '08:00']]])->assertStatus(422);
        $this->putJson('/api/v1/vendor/hours', ['hours' => [['day' => 1, 'open' => '08:00', 'close' => '20:00'], ['day' => 1, 'closed' => true]]])->assertStatus(422);
    }

    public function test_weekly_hours_drive_open_now_including_overnight(): void
    {
        $hours = WeeklyOperatingHours::normalizeList([
            ['day' => 5, 'open' => '18:00', 'close' => '02:00'],
            ['day' => 1, 'open' => '09:00', 'close' => '17:00'],
        ]);
        $tz = config('delivery_slots.timezone') ?: config('app.timezone');

        // Monday 10:00 open, Monday 18:00 closed, Saturday 01:00 open (Friday overnight), Sunday closed.
        $this->assertTrue(WeeklyOperatingHours::isOpenAt($hours, Carbon::parse('2026-11-16 10:00', $tz)));
        $this->assertFalse(WeeklyOperatingHours::isOpenAt($hours, Carbon::parse('2026-11-16 18:00', $tz)));
        $this->assertTrue(WeeklyOperatingHours::isOpenAt($hours, Carbon::parse('2026-11-21 01:00', $tz)));
        $this->assertFalse(WeeklyOperatingHours::isOpenAt($hours, Carbon::parse('2026-11-22 12:00', $tz)));
    }

    public function test_per_order_earnings_only_lists_own_delivered_orders(): void
    {
        $vendor = $this->makeVendor();
        $other = $this->makeVendor();

        $delivered = $this->makeOrder($vendor, 'DELIVERED', ['commission_fee' => 25, 'net_vendor_payout' => 175, 'tax_amount' => 9]);
        $legacy = $this->makeOrder($vendor, 'DELIVERED');
        $this->makeOrder($vendor, 'PENDING');
        $this->makeOrder($other, 'DELIVERED');

        Sanctum::actingAs($vendor->user, ['*']);
        $rows = collect($this->getJson('/api/v1/vendor/earnings/orders')->assertOk()->json('data'));

        $this->assertEqualsCanonicalizing([$delivered->id, $legacy->id], $rows->pluck('order_id')->all());
        $row = $rows->firstWhere('order_id', $delivered->id);
        $this->assertEquals(['subtotal' => 200, 'commission' => 25, 'tax' => 9, 'payout' => 175, 'settlement_status' => 'pending'],
            array_intersect_key($row, array_flip(['subtotal', 'commission', 'tax', 'payout', 'settlement_status'])));
        // Without stored commission, the vendor rate (10%) is applied.
        $this->assertEquals(20, $rows->firstWhere('order_id', $legacy->id)['commission']);
    }

    public function test_per_order_earnings_rows_add_up_to_the_payout(): void
    {
        $vendor = $this->makeVendor();

        // Tax-inclusive subtotal 500 with a 50 coupon: payout = 500 - 50 - 45.
        $couponed = $this->makeOrder($vendor, 'DELIVERED', [
            'subtotal' => 500, 'discount_amount' => 50, 'coupon_code' => 'SAVE50',
            'commission_fee' => 45, 'net_vendor_payout' => 405, 'tax_amount' => 23.81,
        ]);
        // No stored settlement figures: same rule, commission on the discounted base.
        $legacy = $this->makeOrder($vendor, 'DELIVERED', ['subtotal' => 500, 'discount_amount' => 100]);

        Sanctum::actingAs($vendor->user, ['*']);
        $rows = collect($this->getJson('/api/v1/vendor/earnings/orders')->assertOk()->json('data'));

        $row = $rows->firstWhere('order_id', $couponed->id);
        $this->assertEquals(50, $row['discount']);
        $this->assertEquals(50, $row['vendor_discount']);
        $this->assertEquals(0, $row['platform_discount']);
        $this->assertSame('SAVE50', $row['coupon_code']);
        $this->assertTrue($row['tax_included']);
        $this->assertEquals(0, $row['adjustment']);
        $this->assertEqualsWithDelta($row['payout'], $row['subtotal'] - $row['vendor_discount'] - $row['commission'] + $row['adjustment'], 0.001);

        $legacyRow = $rows->firstWhere('order_id', $legacy->id);
        $this->assertEquals(40, $legacyRow['commission']);
        $this->assertEquals(360, $legacyRow['payout']);
        $this->assertEquals(100, $legacyRow['vendor_discount']);
    }

    public function test_per_order_earnings_reports_platform_funded_coupon_share(): void
    {
        $vendor = $this->makeVendor();

        // The payout only absorbed 20 of a 50 coupon; the platform funded 30.
        $order = $this->makeOrder($vendor, 'DELIVERED', [
            'subtotal' => 500, 'discount_amount' => 50, 'commission_fee' => 48, 'net_vendor_payout' => 432,
        ]);

        Sanctum::actingAs($vendor->user, ['*']);
        $row = collect($this->getJson('/api/v1/vendor/earnings/orders')->assertOk()->json('data'))
            ->firstWhere('order_id', $order->id);

        $this->assertEquals(20, $row['vendor_discount']);
        $this->assertEquals(30, $row['platform_discount']);
        $this->assertEquals(0, $row['adjustment']);
    }

    public function test_vendor_kyc_upload_goes_to_private_disk_and_rejects_bad_files(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        $vendor = $this->makeVendor('restaurant', 'pending');
        Sanctum::actingAs($vendor->user, ['*']);

        $this->postJson('/api/v1/vendor/documents', [
            'documents' => [['type' => 'gst_certificate', 'file' => UploadedFile::fake()->image('gst.png')]],
        ])->assertCreated()->assertJsonPath('data.0.type', 'gst_certificate');

        $document = VendorDocument::where('vendor_id', $vendor->id)->firstOrFail();
        Storage::disk('local')->assertExists($document->file_path);
        Storage::disk('public')->assertMissing($document->file_path);

        $this->postJson('/api/v1/vendor/documents', [
            'documents' => [['type' => 'gst_certificate', 'file' => UploadedFile::fake()->create('x.html', 5, 'text/html')]],
        ])->assertStatus(422);
        $this->postJson('/api/v1/vendor/documents', [
            'documents' => [['type' => 'not_a_type', 'file' => UploadedFile::fake()->image('a.png')]],
        ])->assertStatus(422);

        $this->getJson('/api/v1/vendor/documents')->assertOk()->assertJsonCount(1, 'data.documents');
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function makeOrder(Vendor $vendor, string $status, array $extra = []): Order
    {
        return Order::create(array_merge([
            'order_number' => 'ORD_'.Str::upper(Str::random(8)),
            'user_id' => User::factory()->create()->id,
            'vendor_id' => $vendor->id,
            'order_type' => 'food',
            'status' => $status,
            'payment_status' => 'PAID',
            'payment_method' => 'online',
            'subtotal' => 200,
            'total_amount' => 230,
        ], $extra));
    }
}
