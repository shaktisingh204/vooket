<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\AuditLog;
use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Models\JournalLine;
use App\Models\Notification;
use App\Models\Order;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorDocument;
use App\Models\VendorReferral;
use App\Models\VendorReferralRule;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\VendorReferralService;
use App\Services\WithdrawalService;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Restaurant referral programme: recording a referral at vendor registration
 * and admin onboarding, the abuse guards (unknown / ineligible / disabled /
 * self / duplicate), approval with the vendor, completion after the
 * qualifying deliveries with an exactly-once wallet credit per referrer
 * type, expiry, admin review and rules, and the referrer's own view.
 */
class VendorReferralTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['slug' => 'vendor'], ['name' => 'Vendor']);
        $this->travelTo(Carbon::parse('2026-11-20 12:00'));
    }

    // -----------------------------------------------------------------
    // Recording at registration
    // -----------------------------------------------------------------

    public function test_vendor_registering_with_a_referral_code_records_a_pending_referral_with_the_rule_snapshot(): void
    {
        [$referrer] = $this->makeVendor('Spice Villa', 'SPICE1');

        $this->postJson('/api/v1/auth/vendor/register', $this->registration(['referral_code' => ' spice1 ']))
            ->assertCreated();

        $vendor = Vendor::where('business_name', 'Curry House')->sole();
        $referral = VendorReferral::sole();

        $this->assertSame($referrer->id, $referral->referrer_user_id);
        $this->assertSame(VendorReferralRule::TYPE_VENDOR, $referral->referrer_type);
        $this->assertSame($vendor->id, $referral->referred_vendor_id);
        $this->assertSame($vendor->user_id, $referral->referred_user_id);
        $this->assertSame(VendorReferral::STATUS_PENDING, $referral->status);
        $this->assertSame(VendorReferral::SOURCE_REGISTRATION, $referral->source);
        $this->assertSame('500.00', $referral->incentive_amount);
        $this->assertSame(10, $referral->required_orders);
        $this->assertSame(60, $referral->window_days);
        $this->assertTrue(AuditLog::where('action', 'vendor_referral.recorded')->where('entity_id', $referral->id)->exists());
    }

    public function test_registration_with_an_unknown_code_is_rejected_and_no_account_is_created(): void
    {
        $this->postJson('/api/v1/auth/vendor/register', $this->registration(['referral_code' => 'NOPE99']))
            ->assertStatus(422)
            ->assertJsonPath('errors.referral_code.0', 'This referral code is not valid.');

        $this->assertFalse(User::where('email', 'curry@example.com')->exists());
        $this->assertSame(0, VendorReferral::count());
    }

    public function test_codes_from_customers_unapproved_partners_and_disabled_types_cannot_refer_a_restaurant(): void
    {
        User::factory()->create(['referral_code' => 'CUST01', 'user_type' => 'customer', 'is_active' => true]);
        $this->makePartner('PEND01', 'pending');
        $this->makeDriver('DRV001');
        VendorReferralRule::where('referrer_type', VendorReferralRule::TYPE_DRIVER)->update(['is_enabled' => false]);

        foreach (['CUST01', 'PEND01', 'DRV001'] as $code) {
            $this->postJson('/api/v1/auth/vendor/register', $this->registration(['referral_code' => $code]))
                ->assertStatus(422)
                ->assertJsonValidationErrors('referral_code', 'errors');
        }

        $this->assertSame(0, VendorReferral::count());
        $this->assertSame(0, Vendor::count());
    }

    public function test_a_vendor_cannot_refer_itself_through_a_shared_pan_phone_or_email(): void
    {
        [$referrer, $referrerVendor] = $this->makeVendor('Spice Villa', 'SPICE1');
        $referrerVendor->update(['pan_number' => 'ABCDE1234F']);

        $this->postJson('/api/v1/auth/vendor/register', $this->registration(['referral_code' => 'SPICE1', 'pan_number' => 'abcde1234f']))
            ->assertStatus(422)
            ->assertJsonPath('errors.referral_code.0', 'You cannot use your own referral code.');

        // A rider listing a business under their own phone number (different login).
        $partner = $this->makePartner('PART01');
        [, $ownOutlet] = $this->makeVendor('Partner Kitchen', null, 'pending');
        $ownOutlet->update(['phone' => '+91 '.$partner->user->phone]);

        Sanctum::actingAs($this->admin(), ['*']);
        $this->postJson('/api/v1/admin/referrals', ['vendor_id' => $ownOutlet->id, 'referral_code' => 'PART01'])
            ->assertStatus(422)
            ->assertJsonPath('errors.referral_code.0', 'You cannot use your own referral code.');

        $this->assertSame(0, VendorReferral::count());
        $this->assertSame($referrer->id, $referrerVendor->user_id);
    }

    public function test_a_vendor_can_only_be_referred_once(): void
    {
        $this->makeVendor('Spice Villa', 'SPICE1');
        $this->makePartner('PART01');
        [, $target] = $this->makeVendor('Target Foods', 'TARGT1', 'pending');

        $service = app(VendorReferralService::class);
        $service->record($target, 'SPICE1', VendorReferral::SOURCE_ADMIN);

        Sanctum::actingAs($this->admin(), ['*']);

        $this->postJson('/api/v1/admin/referrals', ['vendor_id' => $target->id, 'referral_code' => 'PART01'])
            ->assertStatus(422)
            ->assertJsonPath('errors.referral_code.0', 'This restaurant has already been referred.');

        $this->assertSame(1, VendorReferral::count());
    }

    // -----------------------------------------------------------------
    // Approval, completion and the wallet credit
    // -----------------------------------------------------------------

    public function test_approving_the_vendor_approves_the_referral_and_starts_the_window(): void
    {
        [$referrer] = $this->makeVendor('Spice Villa', 'SPICE1');
        $this->postJson('/api/v1/auth/vendor/register', $this->registration(['referral_code' => 'SPICE1']))->assertCreated();
        $vendor = Vendor::where('business_name', 'Curry House')->sole();

        foreach (['pan_card', 'fssai_license'] as $type) {
            VendorDocument::create([
                'vendor_id' => $vendor->id,
                'type' => $type,
                'file_path' => "vendor-documents/{$vendor->id}/{$type}.pdf",
                'filename' => "{$type}.pdf",
                'status' => 'pending',
            ]);
        }

        Sanctum::actingAs($this->admin(), ['*']);
        $this->postJson("/api/v1/admin/vendors/{$vendor->id}/review", ['action' => 'approve', 'commission_rate' => 15])->assertOk();

        $referral = VendorReferral::sole();
        $this->assertSame(VendorReferral::STATUS_APPROVED, $referral->status);
        $this->assertTrue($referral->approved_at->equalTo(now()));
        $this->assertTrue($referral->expires_at->equalTo(now()->addDays(60)));
        $this->assertTrue(Notification::where('user_id', $referrer->id)->where('data->event', 'referral.vendor_approved')->exists());
    }

    public function test_qualifying_deliveries_complete_the_referral_and_credit_the_partner_wallet_exactly_once(): void
    {
        $partner = $this->makePartner('PART01');
        [$owner, $vendor] = $this->makeVendor('Curry House', null, 'pending');
        app(VendorReferralService::class)->record($vendor, 'PART01', VendorReferral::SOURCE_ADMIN);
        $vendor->update(['status' => 'approved', 'approved_at' => now()]);

        // None of these count: the referrer's and the owner's own orders, a refunded order.
        $this->deliver($vendor, $partner->user);
        $this->deliver($vendor, $owner);
        $this->deliver($vendor, null, 'REFUNDED');

        for ($i = 0; $i < 9; $i++) {
            $this->deliver($vendor);
        }

        $referral = VendorReferral::sole();
        $this->assertSame(VendorReferral::STATUS_APPROVED, $referral->status);
        $this->assertSame(9, $referral->qualifying_orders);
        $this->assertSame(0, WalletTransaction::where('reference_type', VendorReferral::class)->count());

        $this->deliver($vendor);
        $this->deliver($vendor);

        $referral->refresh();
        $this->assertSame(VendorReferral::STATUS_COMPLETED, $referral->status);
        $this->assertNotNull($referral->completed_at);

        $credit = WalletTransaction::where('reference_type', VendorReferral::class)->sole();
        $this->assertSame('INCENTIVE', $credit->type);
        $this->assertSame('500.00', $credit->amount);
        $this->assertSame($credit->id, $referral->wallet_transaction_id);
        $this->assertSame('500.00', Wallet::where('user_id', $partner->user_id)->where('wallet_type', 'delivery_partner')->value('balance'));
        $this->assertTrue(JournalLine::where('account', 'platform_expense')->where('direction', 'debit')->where('amount', '500.00')->exists());
        $this->assertTrue(JournalLine::where('account', 'delivery_partner_wallet')->where('direction', 'credit')->where('amount', '500.00')->exists());
        $this->assertTrue(Notification::where('user_id', $partner->user_id)->where('data->event', 'referral.vendor_completed')->exists());

        // Re-running completion (another delivery, the expiry job, an admin) never pays twice.
        app(VendorReferralService::class)->complete($referral->fresh(), $this->admin());
        $this->assertSame(1, WalletTransaction::where('reference_type', VendorReferral::class)->count());
    }

    public function test_a_rider_referrer_is_credited_to_the_driver_wallet_and_orders_after_the_window_do_not_count(): void
    {
        $driver = $this->makeDriver('DRV001');
        VendorReferralRule::where('referrer_type', VendorReferralRule::TYPE_DRIVER)->update(['incentive_amount' => 250, 'min_delivered_orders' => 2, 'window_days' => 7]);
        [, $vendor] = $this->makeVendor('Curry House');

        app(VendorReferralService::class)->record($vendor, 'DRV001', VendorReferral::SOURCE_ADMIN);
        $referral = VendorReferral::sole();
        $this->assertSame(VendorReferral::STATUS_APPROVED, $referral->status);

        $this->deliver($vendor);
        $this->travel(8)->days();
        $this->deliver($vendor);

        $this->assertSame(VendorReferral::STATUS_APPROVED, $referral->fresh()->status);
        $this->assertSame(1, $referral->fresh()->qualifying_orders);

        $this->artisan('referrals:expire-vendor')->assertSuccessful();
        $this->assertSame(VendorReferral::STATUS_EXPIRED, $referral->fresh()->status);
        $this->assertSame(0, Wallet::where('user_id', $driver->user_id)->where('wallet_type', 'driver')->count());

        // An admin can still complete an expired referral by hand: the driver wallet is credited.
        Sanctum::actingAs($this->admin(), ['*']);
        $this->postJson("/api/v1/admin/referrals/{$referral->id}/review", ['action' => 'complete'])
            ->assertOk()
            ->assertJsonPath('data.status', 'completed');
        $this->assertSame('250.00', Wallet::where('user_id', $driver->user_id)->where('wallet_type', 'driver')->value('balance'));
    }

    public function test_the_expiry_job_completes_a_referral_that_qualified_inside_its_window(): void
    {
        $this->makePartner('PART01');
        VendorReferralRule::where('referrer_type', VendorReferralRule::TYPE_DELIVERY_PARTNER)->update(['min_delivered_orders' => 1]);
        [, $vendor] = $this->makeVendor('Curry House', null, 'pending');
        $referral = app(VendorReferralService::class)->record($vendor, 'PART01', VendorReferral::SOURCE_ADMIN);
        // Approved directly in the database: no observer runs, so nothing is evaluated yet.
        $referral->forceFill(['status' => 'approved', 'approved_at' => now(), 'expires_at' => now()->addDay()])->save();
        Order::create($this->orderAttributes($vendor) + ['status' => 'DELIVERED', 'delivered_at' => now()]);

        $this->travel(2)->days();
        $this->artisan('referrals:expire-vendor')->assertSuccessful();

        $this->assertSame(VendorReferral::STATUS_COMPLETED, $referral->fresh()->status);
    }

    public function test_the_expiry_job_expires_every_overdue_referral_in_one_run(): void
    {
        $this->makePartner('PART01');
        $service = app(VendorReferralService::class);

        $referrals = collect(range(1, 3))->map(function (int $i) use ($service) {
            [, $vendor] = $this->makeVendor("Kitchen {$i}");

            return $service->record($vendor, 'PART01', VendorReferral::SOURCE_ADMIN);
        });

        $this->travel(61)->days();
        $this->artisan('referrals:expire-vendor')->expectsOutput('Expired 3 restaurant referral(s).')->assertSuccessful();

        $referrals->each(fn (VendorReferral $referral) => $this->assertSame(VendorReferral::STATUS_EXPIRED, $referral->fresh()->status));
    }

    public function test_a_dark_store_cannot_be_referred(): void
    {
        $this->makePartner('PART01');
        [, $darkStore] = $this->makeVendor('Dark Store One');
        $darkStore->forceFill(['is_dark_store' => true])->save();

        Sanctum::actingAs($this->admin(), ['*']);
        $this->postJson('/api/v1/admin/referrals', ['vendor_id' => $darkStore->id, 'referral_code' => 'PART01'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('referral_code', 'errors');
        $this->assertSame(0, VendorReferral::count());
    }

    // -----------------------------------------------------------------
    // Admin
    // -----------------------------------------------------------------

    public function test_admin_onboarding_a_vendor_with_a_code_records_an_approved_referral_and_rejects_a_bad_code(): void
    {
        $this->makePartner('PART01');
        $admin = $this->admin();
        Sanctum::actingAs($admin, ['*']);

        $payload = fn (string $code, string $email) => [
            'name' => 'Biryani Point',
            'vendor' => [
                'business_name' => 'Biryani Point',
                'owner_name' => 'Asif',
                'email' => $email,
                'phone' => '97'.random_int(10000000, 99999999),
                'password' => 'secret123',
                'referral_code' => $code,
            ],
        ];

        $this->postJson('/api/v1/admin/restaurants', $payload('BAD000', 'bad@example.com'))
            ->assertStatus(422)
            ->assertJsonValidationErrors('vendor.referral_code', 'errors');
        $this->assertFalse(User::where('email', 'bad@example.com')->exists());

        $this->postJson('/api/v1/admin/restaurants', $payload('PART01', 'biryani@example.com'))->assertCreated();

        $referral = VendorReferral::sole();
        $this->assertSame(VendorReferral::SOURCE_ADMIN, $referral->source);
        $this->assertSame(VendorReferral::STATUS_APPROVED, $referral->status);
        $this->assertSame($admin->id, $referral->created_by);
    }

    public function test_admin_review_actions_and_their_guards(): void
    {
        $this->makePartner('PART01');
        [, $vendor] = $this->makeVendor('Curry House', null, 'pending');
        $referral = app(VendorReferralService::class)->record($vendor, 'PART01', VendorReferral::SOURCE_ADMIN);
        Sanctum::actingAs($this->admin(), ['*']);
        $url = "/api/v1/admin/referrals/{$referral->id}/review";

        $this->postJson($url, ['action' => 'complete'])->assertStatus(422);
        $this->postJson($url, ['action' => 'reject'])->assertStatus(422)->assertJsonValidationErrors('reason', 'errors');

        $this->postJson($url, ['action' => 'reject', 'reason' => 'Duplicate outlet of an existing partner'])
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.rejection_reason', 'Duplicate outlet of an existing partner');

        $this->postJson($url, ['action' => 'approve'])->assertOk()->assertJsonPath('data.status', 'approved');
        $this->postJson($url, ['action' => 'complete'])->assertOk()->assertJsonPath('data.status', 'completed');

        // Money was paid: it can no longer be rejected.
        $this->postJson($url, ['action' => 'reject', 'reason' => 'Changed my mind'])->assertStatus(422);
        $this->assertSame(VendorReferral::STATUS_COMPLETED, $referral->fresh()->status);
        $this->postJson('/api/v1/admin/referrals/999999/review', ['action' => 'approve'])->assertNotFound();
    }

    public function test_admin_register_and_per_referrer_summary_show_who_referred_whom_and_total_earned(): void
    {
        [$referrer, $referrerVendor] = $this->makeVendor('Spice Villa', 'SPICE1');
        $service = app(VendorReferralService::class);
        $admin = $this->admin();

        [, $first] = $this->makeVendor('Curry House', null, 'pending');
        [, $second] = $this->makeVendor('Dosa Corner', null, 'pending');
        $one = $service->record($first, 'SPICE1', VendorReferral::SOURCE_ADMIN);
        $service->record($second, 'SPICE1', VendorReferral::SOURCE_ADMIN);
        $service->approve($one, $admin);
        $service->complete($one->fresh(), $admin);

        Sanctum::actingAs($admin, ['*']);

        $this->getJson('/api/v1/admin/referrals?search=Dosa')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.referred_vendor.business_name', 'Dosa Corner')
            ->assertJsonPath('data.0.referrer.display_name', 'Spice Villa')
            ->assertJsonPath('data.0.referrer.referral_code', 'SPICE1')
            ->assertJsonPath('data.0.referrer.type', 'vendor')
            ->assertJsonPath('data.0.incentive_amount', '500.00')
            ->assertJsonPath('data.0.status', 'pending');

        $this->getJson('/api/v1/admin/referrals')
            ->assertOk()
            ->assertJsonPath('meta.summary.total', 2)
            ->assertJsonPath('meta.summary.completed', 1)
            ->assertJsonPath('meta.summary.total_earned', '500.00')
            ->assertJsonPath('meta.pagination.total', 2);

        $this->getJson('/api/v1/admin/referrals/referrers')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.referrer.id', $referrer->id)
            ->assertJsonPath('data.0.total_referrals', 2)
            ->assertJsonPath('data.0.completed_referrals', 1)
            ->assertJsonPath('data.0.total_earned', '500.00')
            ->assertJsonPath('data.0.pending_incentive', '500.00');

        $this->getJson('/api/v1/admin/referrals?status=bogus')->assertStatus(422);
        $this->assertSame($referrer->id, $referrerVendor->user_id);
    }

    public function test_rules_are_validated_audited_and_only_apply_to_new_referrals(): void
    {
        $this->makePartner('PART01');
        [, $existingVendor] = $this->makeVendor('Curry House', null, 'pending');
        $existing = app(VendorReferralService::class)->record($existingVendor, 'PART01', VendorReferral::SOURCE_ADMIN);

        Sanctum::actingAs($this->admin(), ['*']);

        $this->putJson('/api/v1/admin/referrals/rules', ['rules' => [
            ['referrer_type' => 'delivery_partner', 'is_enabled' => true, 'incentive_amount' => 100, 'min_delivered_orders' => 5, 'window_days' => 0],
        ]])->assertStatus(422)->assertJsonValidationErrors('rules.0.window_days', 'errors');

        $this->putJson('/api/v1/admin/referrals/rules', ['rules' => [
            ['referrer_type' => 'customer', 'is_enabled' => true, 'incentive_amount' => 100, 'min_delivered_orders' => 5, 'window_days' => 30],
        ]])->assertStatus(422);

        $this->putJson('/api/v1/admin/referrals/rules', ['rules' => [
            ['referrer_type' => 'delivery_partner', 'is_enabled' => true, 'incentive_amount' => 750.5, 'min_delivered_orders' => 5, 'window_days' => 30],
        ]])->assertOk()->assertJsonPath('data.1.incentive_amount', '750.50');

        $this->assertTrue(AuditLog::where('action', 'vendor_referral_rule.updated')->exists());
        $this->assertSame('500.00', $existing->fresh()->incentive_amount);

        [, $newVendor] = $this->makeVendor('Dosa Corner', null, 'pending');
        $new = app(VendorReferralService::class)->record($newVendor, 'PART01', VendorReferral::SOURCE_ADMIN);
        $this->assertSame('750.50', $new->incentive_amount);
        $this->assertSame(5, $new->required_orders);
    }

    public function test_admin_permissions_are_enforced_per_action(): void
    {
        $this->makePartner('PART01');
        [, $vendor] = $this->makeVendor('Curry House', null, 'pending');
        $referral = app(VendorReferralService::class)->record($vendor, 'PART01', VendorReferral::SOURCE_ADMIN);

        Sanctum::actingAs($this->limitedAdmin(['referrals.view']), ['*']);
        $this->getJson('/api/v1/admin/referrals')->assertOk();
        $this->getJson('/api/v1/admin/referrals/rules')->assertOk();
        $this->postJson("/api/v1/admin/referrals/{$referral->id}/review", ['action' => 'approve'])->assertForbidden();
        $this->putJson('/api/v1/admin/referrals/rules', ['rules' => []])->assertForbidden();

        Sanctum::actingAs($this->limitedAdmin(['orders.view']), ['*']);
        $this->getJson('/api/v1/admin/referrals')->assertForbidden();

        // A referrer (vendor) can never reach the admin register.
        [$owner] = $this->makeVendor('Spice Villa', 'SPICE1');
        Sanctum::actingAs($owner, ['*']);
        $this->getJson('/api/v1/admin/referrals')->assertForbidden();

        $this->assertSame(VendorReferral::STATUS_PENDING, $referral->fresh()->status);
    }

    // -----------------------------------------------------------------
    // Referrer view
    // -----------------------------------------------------------------

    public function test_referrer_sees_their_code_programme_referrals_and_earnings_only(): void
    {
        $partner = $this->makePartner('PART01');
        $this->makePartner('OTHER1');
        [, $vendor] = $this->makeVendor('Curry House', null, 'pending');
        [, $otherVendor] = $this->makeVendor('Dosa Corner', null, 'pending');
        $service = app(VendorReferralService::class);
        $mine = $service->record($vendor, 'PART01', VendorReferral::SOURCE_ADMIN);
        $service->record($otherVendor, 'OTHER1', VendorReferral::SOURCE_ADMIN);
        $service->approve($mine, $this->admin());
        $service->complete($mine->fresh(), $this->admin());

        Sanctum::actingAs($partner->user, ['*']);

        $this->getJson('/api/v1/restaurant-referrals')
            ->assertOk()
            ->assertJsonPath('data.referral_code', 'PART01')
            ->assertJsonPath('data.referrer_type', 'delivery_partner')
            ->assertJsonPath('data.can_refer', true)
            ->assertJsonPath('data.program.incentive_amount', '500.00')
            ->assertJsonPath('data.summary.total', 1)
            ->assertJsonPath('data.summary.total_earned', '500.00')
            ->assertJsonCount(1, 'data.referrals')
            ->assertJsonPath('data.referrals.0.restaurant_name', 'Curry House')
            ->assertJsonPath('data.referrals.0.status', 'completed');

        // A customer is not part of the restaurant programme.
        Sanctum::actingAs(User::factory()->create(['user_type' => 'customer', 'is_active' => true]), ['*']);
        $this->getJson('/api/v1/restaurant-referrals')
            ->assertOk()
            ->assertJsonPath('data.can_refer', false)
            ->assertJsonPath('data.referral_code', null);
    }

    public function test_referrer_gets_a_vendor_portal_sign_up_link_with_the_code_only_when_they_can_refer(): void
    {
        config(['frontend.vendor_web_url' => 'https://vendor.vooket.test']);
        $partner = $this->makePartner('PART01');
        Sanctum::actingAs($partner->user, ['*']);

        $this->getJson('/api/v1/restaurant-referrals')
            ->assertOk()
            ->assertJsonPath('data.register_url', 'https://vendor.vooket.test/register?ref=PART01');

        // Programme switched off for this referrer type: no invite link.
        VendorReferralRule::where('referrer_type', VendorReferralRule::TYPE_DELIVERY_PARTNER)->update(['is_enabled' => false]);
        $this->getJson('/api/v1/restaurant-referrals')
            ->assertOk()
            ->assertJsonPath('data.can_refer', false)
            ->assertJsonPath('data.register_url', null);

        // A customer never gets one.
        Sanctum::actingAs(User::factory()->create(['user_type' => 'customer', 'is_active' => true]), ['*']);
        $this->getJson('/api/v1/restaurant-referrals')->assertOk()->assertJsonPath('data.register_url', null);
    }

    public function test_production_without_a_public_vendor_portal_url_shares_no_link(): void
    {
        $partner = $this->makePartner('PART01');
        Sanctum::actingAs($partner->user, ['*']);
        $this->app->detectEnvironment(fn () => 'production');

        foreach (['http://localhost:5175', 'http://vendor.vooket.test', 'not a url'] as $url) {
            config(['frontend.vendor_web_url' => $url]);
            $this->getJson('/api/v1/restaurant-referrals')
                ->assertOk()
                ->assertJsonPath('data.referral_code', 'PART01')
                ->assertJsonPath('data.register_url', null);
        }

        config(['frontend.vendor_web_url' => 'https://vendor.vooket.test']);
        $this->getJson('/api/v1/restaurant-referrals')
            ->assertOk()
            ->assertJsonPath('data.register_url', 'https://vendor.vooket.test/register?ref=PART01');
    }

    public function test_an_approved_vendor_without_a_code_gets_one_generated(): void
    {
        [$owner] = $this->makeVendor('Spice Villa');
        $this->assertNull($owner->referral_code);

        Sanctum::actingAs($owner, ['*']);
        $code = $this->getJson('/api/v1/restaurant-referrals')->assertOk()->json('data.referral_code');

        $this->assertMatchesRegularExpression('/^[A-Z0-9]{6}$/', $code);
        $this->assertSame($code, $owner->fresh()->referral_code);
    }

    // -----------------------------------------------------------------
    // Withdrawing the incentive
    // -----------------------------------------------------------------

    public function test_a_credited_incentive_is_withdrawable_by_a_delivery_partner_and_only_once(): void
    {
        $this->withoutPayoutFloors();
        $partner = $this->makePartner('PART01');
        $partner->update(['bank_account_name' => 'Partner', 'bank_account_number' => '1234567890', 'bank_ifsc' => 'HDFC0001234']);
        [, $vendor] = $this->makeVendor('Curry House');
        $referral = app(VendorReferralService::class)->record($vendor, 'PART01', VendorReferral::SOURCE_ADMIN);

        $withdrawals = app(WithdrawalService::class);

        // Approved but not completed: nothing to withdraw yet.
        $this->assertSame('0.00', $withdrawals->partnerAvailableBalance($partner->user, 'delivery_partner')->major());

        app(VendorReferralService::class)->complete($referral, $this->admin());

        $this->assertSame('500.00', $withdrawals->partnerAvailableBalance($partner->user, 'delivery_partner')->major());
        $this->assertSame('500.00', $withdrawals->partnerMaximumPayout($partner->user, 'delivery_partner')->major());

        $payout = $withdrawals->requestPartnerWithdrawal($partner->user, Money::fromMajor('500'));
        $this->assertSame('500.00', Money::fromMajor($payout->amount)->major());
        $this->assertSame('0.00', $withdrawals->partnerAvailableBalance($partner->user, 'delivery_partner')->major());

        // The same incentive can never be withdrawn twice.
        $this->expectException(\Throwable::class);
        $withdrawals->requestPartnerWithdrawal($partner->user, Money::fromMajor('1'));
    }

    public function test_a_credited_incentive_is_withdrawable_by_a_rider_and_a_vendor_from_their_own_wallet_type_only(): void
    {
        $this->withoutPayoutFloors();
        $driver = $this->makeDriver('DRV001');
        [, $referrerVendor] = $this->makeVendor('Spice Route', 'VEND01');
        [, $a] = $this->makeVendor('Curry House');
        [, $b] = $this->makeVendor('Tandoor Hut');
        $service = app(VendorReferralService::class);
        $service->complete($service->record($a, 'DRV001', VendorReferral::SOURCE_ADMIN), $this->admin());
        $service->complete($service->record($b, 'VEND01', VendorReferral::SOURCE_ADMIN), $this->admin());

        $withdrawals = app(WithdrawalService::class);

        $this->assertSame('500.00', $withdrawals->partnerAvailableBalance($driver->user, 'driver')->major());
        $this->assertSame('500.00', $withdrawals->vendorAvailableBalance($referrerVendor->fresh())->major());
        $this->assertSame('500.00', $withdrawals->vendorMaximumPayout($referrerVendor->fresh())->major());

        // A driver referral never counts towards a delivery-partner or vendor balance.
        $this->assertSame('0.00', $withdrawals->partnerAvailableBalance($driver->user, 'delivery_partner')->major());
    }

    // -----------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------

    /**
     * @return array{0: User, 1: Vendor}
     */
    private function makeVendor(string $name, ?string $code = null, string $status = 'approved'): array
    {
        $owner = User::factory()->create([
            'user_type' => 'vendor',
            'is_active' => true,
            'referral_code' => $code,
            'phone' => '98'.random_int(10000000, 99999999),
        ]);
        $owner->roles()->attach(Role::where('slug', 'vendor')->value('id'));

        $vendor = Vendor::create([
            'user_id' => $owner->id,
            'business_name' => $name,
            'owner_name' => 'Owner '.$name,
            'email' => $owner->email,
            'phone' => $owner->phone,
            'vendor_type' => 'restaurant',
            'status' => $status,
            'approved_at' => $status === 'approved' ? now() : null,
            'is_active' => true,
        ]);

        return [$owner, $vendor];
    }

    private function makePartner(string $code, string $status = 'approved'): DeliveryPartner
    {
        $user = User::factory()->create([
            'user_type' => 'delivery_partner',
            'is_active' => true,
            'referral_code' => $code,
            'phone' => '96'.random_int(10000000, 99999999),
        ]);

        return DeliveryPartner::create([
            'user_id' => $user->id,
            'status' => $status,
            'service_type' => 'food',
            'is_online' => false,
        ]);
    }

    private function makeDriver(string $code): Driver
    {
        $user = User::factory()->create([
            'user_type' => 'driver',
            'is_active' => true,
            'referral_code' => $code,
            'phone' => '95'.random_int(10000000, 99999999),
        ]);

        return Driver::factory()->create(['user_id' => $user->id]);
    }

    /**
     * @return array<string, mixed>
     */
    private function orderAttributes(Vendor $vendor, ?User $customer = null, string $paymentStatus = 'paid'): array
    {
        $customer ??= User::factory()->create(['user_type' => 'customer', 'is_active' => true]);

        return [
            'order_number' => 'ORD_'.Str::upper(Str::random(8)),
            'user_id' => $customer->id,
            'vendor_id' => $vendor->id,
            'order_type' => 'food',
            'payment_status' => $paymentStatus,
            'payment_method' => 'online',
            'subtotal' => 200,
            'delivery_fee' => 30,
            'total_amount' => 230,
        ];
    }

    /**
     * An order delivered now, through a status change (as every delivery path does).
     */
    private function deliver(Vendor $vendor, ?User $customer = null, string $paymentStatus = 'paid'): Order
    {
        $order = Order::create($this->orderAttributes($vendor, $customer, $paymentStatus) + ['status' => 'OUT_FOR_DELIVERY']);
        $order->update(['status' => 'DELIVERED', 'delivered_at' => now()]);

        return $order;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function registration(array $overrides = []): array
    {
        return $overrides + [
            'vendor_type' => 'restaurant',
            'business_name' => 'Curry House',
            'owner_name' => 'Meena Rao',
            'email' => 'curry@example.com',
            'phone' => '9123456780',
            'password' => 'secret123',
            'fssai_number' => '12345678901234',
            'avg_prep_time_min' => 25,
            'opens_at' => '10:00',
            'closes_at' => '23:00',
        ];
    }

    /**
     * No minimum balance has to stay in a vendor / partner wallet after a payout.
     */
    private function withoutPayoutFloors(): void
    {
        config(['partner_payout.min_wallet_balance' => '0', 'vendor_payout.min_wallet_balance' => '0']);
        AppSetting::whereIn('key', ['partner_min_wallet_balance', 'vendor_min_wallet_balance'])->delete();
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
