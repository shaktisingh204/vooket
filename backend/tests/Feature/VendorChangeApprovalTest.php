<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\AuditLog;
use App\Models\Payout;
use App\Models\Permission;
use App\Models\Restaurant;
use App\Models\Role;
use App\Models\Settlement;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorChangeRequest;
use App\Services\VendorChangeRequestService;
use App\Services\WalletService;
use App\Services\WeeklyOperatingHours;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Vendor changes that wait for an admin: weekly opening hours (split shifts
 * of up to three slots a day, holidays) and a changed payout bank account.
 */
class VendorChangeApprovalTest extends TestCase
{
    use RefreshDatabase;

    /** 2026-11-16 is a Monday (day 1); 2026-11-22 is a Sunday (day 0). */
    private const MONDAY = '2026-11-16';

    private const SUNDAY = '2026-11-22';

    // ---------------------------------------------------------------- hours

    public function test_pending_hours_do_not_change_open_now_until_an_admin_approves_them(): void
    {
        [$vendor, $restaurant] = $this->restaurantVendor();
        $this->travelTo($this->local(self::MONDAY.' 16:00'));
        Sanctum::actingAs($vendor->user, ['*']);

        // Legacy default hours 09:00-22:00: open at 16:00 on Monday.
        $this->assertTrue($restaurant->fresh()->is_open_now);

        $this->putJson('/api/v1/vendor/hours', ['hours' => $this->splitShiftWeek()])
            ->assertOk()
            ->assertJsonPath('message', 'New hours sent for admin approval')
            ->assertJsonPath('data.hours.1.slots', [['open' => '09:00', 'close' => '22:00']])
            ->assertJsonPath('data.pending_change.status', 'pending')
            ->assertJsonPath('data.pending_change.requested.hours.1.slots', [
                ['open' => '11:00', 'close' => '15:00'],
                ['open' => '18:00', 'close' => '23:00'],
            ])
            ->assertJsonPath('data.pending_change.requested.hours.0.closed', true);

        // Still the approved hours for customers.
        $this->assertTrue($restaurant->fresh()->is_open_now);
        $this->getJson("/api/v1/food/restaurants/{$restaurant->id}")->assertOk()->assertJsonPath('data.is_open_now', true);
        $this->assertNull(WeeklyOperatingHours::extract($restaurant->fresh()->opening_hours));

        $admin = $this->admin();
        Sanctum::actingAs($admin, ['*']);
        $requestId = $this->getJson('/api/v1/admin/vendor-change-requests')
            ->assertOk()
            ->assertJsonPath('meta.pending_count', 1)
            ->assertJsonPath('data.0.type', 'opening_hours')
            ->assertJsonPath('data.0.vendor.id', $vendor->id)
            ->assertJsonPath('data.0.previous.hours.1.slots.0.open', '09:00')
            ->json('data.0.id');

        $this->postJson("/api/v1/admin/vendor-change-requests/{$requestId}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.reviewed_by.id', $admin->id);

        // 16:00 falls in the afternoon break between the two shifts.
        $this->assertFalse($restaurant->fresh()->is_open_now);
        $this->getJson("/api/v1/food/restaurants/{$restaurant->id}")
            ->assertOk()
            ->assertJsonPath('data.is_open_now', false)
            ->assertJsonPath('data.opens_at_label', 'Opens at 6:00 PM');

        $this->travelTo($this->local(self::MONDAY.' 12:00'));
        $this->assertTrue($restaurant->fresh()->is_open_now, 'First shift');
        $this->travelTo($this->local(self::MONDAY.' 19:30'));
        $this->assertTrue($restaurant->fresh()->is_open_now, 'Second shift');
        $this->travelTo($this->local(self::SUNDAY.' 12:00'));
        $this->assertFalse($restaurant->fresh()->is_open_now, 'Sunday is a holiday');

        $audit = AuditLog::where('action', 'vendor.change_request.approved')->sole();
        $this->assertSame($admin->id, $audit->user_id);
        $this->assertSame($vendor->id, $audit->meta['vendor_id']);
    }

    public function test_a_suspended_vendor_cannot_change_hours_from_the_profile_without_approval(): void
    {
        [$vendor, $restaurant] = $this->restaurantVendor(['status' => 'suspended', 'approved_at' => now()->subMonth(), 'is_active' => false]);
        Sanctum::actingAs($vendor->user, ['*']);
        $before = [$restaurant->opens_at, $restaurant->closes_at];

        $this->putJson('/api/v1/vendor/profile', ['opens_at' => '06:00', 'closes_at' => '11:00'])->assertOk();

        $restaurant->refresh();
        $this->assertSame($before, [$restaurant->opens_at, $restaurant->closes_at]);
        $this->assertNull(WeeklyOperatingHours::extract($restaurant->opening_hours));

        $change = VendorChangeRequest::query()->where('vendor_id', $vendor->id)->sole();
        $this->assertSame(VendorChangeRequest::TYPE_OPENING_HOURS, $change->type);
        $this->assertSame('pending', $change->status);
        $this->assertSame([['open' => '06:00', 'close' => '11:00']], $change->payload['hours'][1]['slots']);
    }

    public function test_a_pending_application_still_sets_its_hours_directly(): void
    {
        [$vendor, $restaurant] = $this->restaurantVendor(['status' => 'pending', 'is_active' => false]);
        Sanctum::actingAs($vendor->user, ['*']);

        $this->putJson('/api/v1/vendor/profile', ['opens_at' => '06:00', 'closes_at' => '11:00'])->assertOk();

        $this->assertSame('06:00', substr((string) $restaurant->fresh()->opens_at, 0, 5));
        $this->assertSame(0, VendorChangeRequest::query()->where('vendor_id', $vendor->id)->count());
    }

    public function test_admin_outlet_hours_edit_reaches_the_saved_weekly_schedule(): void
    {
        [$vendor, $restaurant] = $this->restaurantVendor();
        app(VendorChangeRequestService::class)->applyHours($vendor, $this->splitShiftWeek());
        Sanctum::actingAs($this->admin(), ['*']);

        $this->putJson("/api/v1/admin/restaurants/{$restaurant->id}", ['opens_at' => '08:00', 'closes_at' => '20:00'])->assertOk();

        $hours = $restaurant->fresh()->opening_hours;
        $this->assertSame([['open' => '08:00', 'close' => '20:00']], $hours[1]['slots']);
        $this->assertSame([['open' => '08:00', 'close' => '20:00']], $hours[3]['slots']);
        $this->assertTrue($hours[0]['closed'], 'The weekly holiday stays');

        // Re-sending the same window leaves the schedule alone.
        $this->putJson("/api/v1/admin/restaurants/{$restaurant->id}", ['name' => 'Renamed', 'opens_at' => '08:00', 'closes_at' => '20:00'])->assertOk();
        $this->assertSame($hours, $restaurant->fresh()->opening_hours);
    }

    public function test_rejected_hours_are_never_applied_and_the_vendor_sees_the_reason(): void
    {
        [$vendor, $restaurant] = $this->restaurantVendor();
        Sanctum::actingAs($vendor->user, ['*']);
        $this->putJson('/api/v1/vendor/hours', ['hours' => $this->splitShiftWeek()])->assertOk();
        $requestId = VendorChangeRequest::sole()->id;

        Sanctum::actingAs($this->admin(), ['*']);
        $this->postJson("/api/v1/admin/vendor-change-requests/{$requestId}/reject", [])
            ->assertStatus(422)
            ->assertJsonValidationErrors('reason', 'errors');
        $this->postJson("/api/v1/admin/vendor-change-requests/{$requestId}/reject", ['reason' => 'Lunch break looks too long'])
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected');

        // A decided request cannot be decided again.
        $this->postJson("/api/v1/admin/vendor-change-requests/{$requestId}/approve")->assertStatus(409);

        $this->assertNull(WeeklyOperatingHours::extract($restaurant->fresh()->opening_hours));

        Sanctum::actingAs($vendor->user, ['*']);
        $this->getJson('/api/v1/vendor/hours')
            ->assertOk()
            ->assertJsonPath('data.pending_change', null)
            ->assertJsonPath('data.last_rejected_change.review_note', 'Lunch break looks too long');
    }

    public function test_a_new_submission_supersedes_the_pending_one_and_resubmitting_current_hours_withdraws_it(): void
    {
        [$vendor] = $this->restaurantVendor();
        Sanctum::actingAs($vendor->user, ['*']);

        $this->putJson('/api/v1/vendor/hours', ['hours' => $this->splitShiftWeek()])->assertOk();
        $week = $this->splitShiftWeek();
        $week[2] = ['day' => 2, 'slots' => [['open' => '07:00', 'close' => '10:00'], ['open' => '12:00', 'close' => '14:00'], ['open' => '17:00', 'close' => '01:00']]];
        $this->putJson('/api/v1/vendor/hours', ['hours' => $week])
            ->assertOk()
            ->assertJsonCount(3, 'data.pending_change.requested.hours.2.slots');

        $this->assertSame(
            ['superseded', 'pending'],
            VendorChangeRequest::orderBy('id')->pluck('status')->all(),
        );

        // Sending the approved hours again (every day 09:00-22:00) withdraws the request.
        $approved = collect(range(0, 6))->map(fn (int $day) => ['day' => $day, 'open' => '09:00', 'close' => '22:00'])->all();
        $this->putJson('/api/v1/vendor/hours', ['hours' => $approved])
            ->assertOk()
            ->assertJsonPath('message', 'Your hours are unchanged')
            ->assertJsonPath('data.pending_change', null);
        $this->assertFalse(VendorChangeRequest::pending()->exists());
    }

    public function test_hours_validation_limits_slots_and_rejects_overlaps(): void
    {
        [$vendor] = $this->restaurantVendor();
        Sanctum::actingAs($vendor->user, ['*']);

        $fourSlots = [['open' => '06:00', 'close' => '07:00'], ['open' => '08:00', 'close' => '09:00'], ['open' => '10:00', 'close' => '11:00'], ['open' => '12:00', 'close' => '13:00']];
        $this->putJson('/api/v1/vendor/hours', ['hours' => [['day' => 1, 'slots' => $fourSlots]]])
            ->assertStatus(422)->assertJsonValidationErrors('hours.0.slots', 'errors');

        $this->putJson('/api/v1/vendor/hours', ['hours' => [['day' => 1, 'slots' => [['open' => '10:00', 'close' => '15:00'], ['open' => '14:00', 'close' => '18:00']]]]])
            ->assertStatus(422)->assertJsonValidationErrors('hours.0.slots', 'errors');

        // An overnight slot runs into the next morning, so a later early slot overlaps it.
        $this->putJson('/api/v1/vendor/hours', ['hours' => [['day' => 1, 'slots' => [['open' => '18:00', 'close' => '02:00'], ['open' => '20:00', 'close' => '21:00']]]]])
            ->assertStatus(422)->assertJsonValidationErrors('hours.0.slots', 'errors');

        $this->putJson('/api/v1/vendor/hours', ['hours' => [['day' => 1, 'slots' => [['open' => '10:00', 'close' => '10:00']]]]])
            ->assertStatus(422)->assertJsonValidationErrors('hours.0.slots.0.close', 'errors');

        $this->putJson('/api/v1/vendor/hours', ['hours' => [['day' => 1, 'slots' => [['open' => '25:00', 'close' => '10:00']]]]])
            ->assertStatus(422)->assertJsonValidationErrors('hours.0.slots.0.open', 'errors');

        $this->putJson('/api/v1/vendor/hours', ['hours' => [['day' => 1]]])
            ->assertStatus(422)->assertJsonValidationErrors('hours.0.open', 'errors');

        $this->assertFalse(VendorChangeRequest::exists());
    }

    public function test_admin_approval_needs_the_vendor_approve_permission(): void
    {
        [$vendor] = $this->restaurantVendor();
        Sanctum::actingAs($vendor->user, ['*']);
        $this->putJson('/api/v1/vendor/hours', ['hours' => $this->splitShiftWeek()])->assertOk();
        $requestId = VendorChangeRequest::sole()->id;

        // The vendor itself never reaches the admin queue.
        $this->getJson('/api/v1/admin/vendor-change-requests')->assertForbidden();

        Sanctum::actingAs($this->limitedAdmin(['vendors.view']), ['*']);
        $this->getJson('/api/v1/admin/vendor-change-requests?vendor_id='.$vendor->id)->assertOk()->assertJsonCount(1, 'data');
        $this->postJson("/api/v1/admin/vendor-change-requests/{$requestId}/approve")->assertForbidden();

        Sanctum::actingAs($this->limitedAdmin(['vendors.view', 'vendors.approve']), ['*']);
        $this->postJson("/api/v1/admin/vendor-change-requests/{$requestId}/approve")->assertOk();
    }

    public function test_migration_copies_saved_single_windows_into_slots(): void
    {
        [, $restaurant] = $this->restaurantVendor();
        DB::table('restaurants')->where('id', $restaurant->id)->update(['opening_hours' => json_encode([
            ['day' => 0, 'open' => null, 'close' => null, 'closed' => true],
            ['day' => 1, 'open' => '10:00', 'close' => '22:00', 'closed' => false],
        ])]);

        $migration = include database_path('migrations/2026_11_27_143100_add_time_slots_to_outlet_opening_hours.php');
        $migration->up();
        $migration->up();

        $saved = json_decode((string) DB::table('restaurants')->where('id', $restaurant->id)->value('opening_hours'), true);
        $this->assertSame([], $saved[0]['slots']);
        $this->assertSame([['open' => '10:00', 'close' => '22:00']], $saved[1]['slots']);
        $this->assertSame('10:00', $saved[1]['open'], 'The single-window keys stay for older readers');
    }

    // ----------------------------------------------------------------- bank

    public function test_first_bank_account_is_saved_directly_and_later_changes_wait_for_approval(): void
    {
        AppSetting::where('key', 'vendor_min_wallet_balance')->update(['value' => '0']);
        config(['vendor_payout.min_wallet_balance' => '0']);

        [$vendor] = $this->restaurantVendor();
        Sanctum::actingAs($vendor->user, ['*']);

        $this->putJson('/api/v1/vendor/profile/bank', $this->bank('50200012345678', 'HDFC0001234'))
            ->assertOk()
            ->assertJsonPath('message', 'Bank details saved')
            ->assertJsonPath('data.bank_account_number', '50200012345678')
            ->assertJsonPath('data.pending_bank_change', null);

        $this->putJson('/api/v1/vendor/profile/bank', $this->bank('998877665544', 'ICIC0005555', 'ICICI Bank'))
            ->assertOk()
            ->assertJsonPath('data.bank_account_number', '50200012345678')
            ->assertJsonPath('data.pending_bank_change.status', 'pending')
            ->assertJsonPath('data.pending_bank_change.requested.bank_account_number', '••••••••5544')
            ->assertJsonPath('data.pending_bank_change.requested.bank_ifsc', 'ICIC0005555');

        $this->assertSame('50200012345678', $vendor->fresh()->bank_account_number);
        $this->getJson('/api/v1/vendor/me')
            ->assertOk()
            ->assertJsonPath('data.vendor.bank_account_number', '50200012345678')
            ->assertJsonPath('data.vendor.pending_bank_change.requested.bank_name', 'ICICI Bank');

        // The full new account number is never echoed back to the vendor panel
        // nor stored unencrypted.
        $this->assertStringNotContainsString('998877665544', (string) DB::table('vendor_change_requests')->value('payload'));

        // A payout requested meanwhile goes to the approved account.
        app(WalletService::class)->credit($vendor->user, 'vendor', 500, 'SETTLEMENT', 'test', $vendor->id, 'Net earnings', 'vendor-net:'.$vendor->id);
        $this->openSettlement($vendor, 500);
        $payoutId = $this->postJson('/api/v1/vendor/payouts', ['amount' => 100])->assertCreated()->json('data.id');
        $this->assertSame('50200012345678', Payout::findOrFail($payoutId)->bank_account_number);

        $admin = $this->admin();
        Sanctum::actingAs($admin, ['*']);
        $requestId = $this->getJson('/api/v1/admin/vendor-change-requests?type=bank_details')
            ->assertOk()
            ->assertJsonPath('data.0.requested.bank_account_number', '998877665544')
            ->assertJsonPath('data.0.previous.bank_account_number', '50200012345678')
            ->json('data.0.id');
        $this->postJson("/api/v1/admin/vendor-change-requests/{$requestId}/approve")->assertOk();

        $vendor->refresh();
        $this->assertSame('998877665544', $vendor->bank_account_number);
        $this->assertSame('ICIC0005555', $vendor->bank_ifsc);

        $approval = AuditLog::where('action', 'vendor.change_request.approved')->sole();
        $this->assertSame($admin->id, $approval->user_id);
        $this->assertSame('••••••••5544', $approval->new_values['bank_account_number']);
        $this->assertSame($admin->id, AuditLog::where('action', 'vendor.bank_details.updated')->latest('id')->first()->user_id);
    }

    public function test_bank_changes_from_the_profile_form_also_wait_for_approval(): void
    {
        [$vendor] = $this->restaurantVendor([
            'bank_account_name' => 'Owner',
            'bank_account_number' => '50200012345678',
            'bank_ifsc' => 'HDFC0001234',
            'bank_name' => 'HDFC Bank',
        ]);
        Sanctum::actingAs($vendor->user, ['*']);

        // Re-sending the approved account with other edits is not a change request.
        $this->putJson('/api/v1/vendor/profile', ['owner_name' => 'New Owner', 'bank_account_number' => '50200012345678', 'bank_ifsc' => 'HDFC0001234'])
            ->assertOk()
            ->assertJsonPath('message', 'Profile updated');
        $this->assertFalse(VendorChangeRequest::exists());

        $this->putJson('/api/v1/vendor/profile', ['bank_account_number' => '112233445566'])
            ->assertOk()
            ->assertJsonPath('message', 'Profile updated. The new bank account will apply after admin approval.')
            ->assertJsonPath('data.pending_bank_change.requested.bank_ifsc', 'HDFC0001234');

        $this->assertSame('50200012345678', $vendor->fresh()->bank_account_number);
        $this->assertSame('New Owner', $vendor->fresh()->owner_name);
    }

    // --------------------------------------------------------------- helpers

    /**
     * Monday split shift, Sunday holiday, other days one long shift.
     *
     * @return list<array<string, mixed>>
     */
    private function splitShiftWeek(): array
    {
        return array_map(fn (int $day) => match ($day) {
            0 => ['day' => 0, 'closed' => true],
            1 => ['day' => 1, 'closed' => false, 'slots' => [['open' => '18:00', 'close' => '23:00'], ['open' => '11:00', 'close' => '15:00']]],
            default => ['day' => $day, 'slots' => [['open' => '10:00', 'close' => '22:00']]],
        }, range(0, 6));
    }

    /**
     * @return array<string, string>
     */
    private function bank(string $number, string $ifsc, string $bankName = 'HDFC Bank'): array
    {
        return [
            'bank_account_name' => 'Spice Owner',
            'bank_account_number' => $number,
            'bank_account_number_confirmation' => $number,
            'bank_ifsc' => $ifsc,
            'bank_name' => $bankName,
        ];
    }

    private function openSettlement(Vendor $vendor, float $net): Settlement
    {
        $settlement = Settlement::create([
            'settlement_number' => 'STL_'.strtoupper(Str::random(10)),
            'party_type' => 'vendor',
            'vendor_id' => $vendor->id,
            'gross_earnings' => $net,
            'total_commission' => 0,
            'net_payable' => $net,
            'status' => 'processing',
            'period_type' => 'daily',
            'period_start' => now()->subDay()->format('Y-m-d'),
            'period_end' => now()->subDay()->format('Y-m-d'),
        ]);

        $settlement->settlementItems()->create([
            'source_type' => 'order',
            'source_id' => random_int(100000, 999999),
            'amount' => $net,
            'direction' => 'credit',
            'description' => 'Net payout for a test order',
            'meta' => ['gross' => $net, 'commission' => 0, 'net' => $net],
        ]);

        return $settlement;
    }

    private function local(string $time): Carbon
    {
        return Carbon::parse($time, config('delivery_slots.timezone') ?: config('app.timezone'));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array{0: Vendor, 1: Restaurant}
     */
    private function restaurantVendor(array $overrides = []): array
    {
        $user = User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);
        $user->roles()->attach(Role::firstOrCreate(['slug' => 'vendor'], ['name' => 'Vendor']));

        $vendor = Vendor::create(array_merge([
            'user_id' => $user->id,
            'business_name' => 'Spice '.Str::random(5),
            'owner_name' => 'Owner',
            'email' => Str::random(6).'@example.com',
            'phone' => '9898989898',
            'vendor_type' => 'restaurant',
            'status' => 'approved',
            'commission_rate' => 10,
            'is_active' => true,
        ], $overrides));

        $restaurant = $vendor->ensureOutlet();
        $restaurant->update(['is_open' => true]);

        return [$vendor, $restaurant->fresh()];
    }

    private function admin(): User
    {
        $admin = User::factory()->create(['user_type' => 'admin', 'is_active' => true]);
        $admin->roles()->sync([Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin', 'is_system' => true])->id]);

        return $admin;
    }

    /**
     * @param  list<string>  $slugs
     */
    private function limitedAdmin(array $slugs): User
    {
        $role = Role::create(['slug' => 'ops_'.Str::lower(Str::random(6)), 'name' => 'Ops '.Str::random(6), 'is_system' => false]);
        $role->permissions()->sync(collect($slugs)->map(
            fn (string $slug) => Permission::firstOrCreate(['slug' => $slug], ['name' => $slug, 'module' => explode('.', $slug)[0]])->id
        ));

        $admin = User::factory()->create(['user_type' => 'admin', 'is_active' => true]);
        $admin->roles()->sync([$role->id]);

        return $admin;
    }
}
