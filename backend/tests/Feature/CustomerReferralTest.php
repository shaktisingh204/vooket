<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Order;
use App\Models\Permission;
use App\Models\Referral;
use App\Models\ReferralRule;
use App\Models\Role;
use App\Models\User;
use App\Models\UserDevice;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\CustomerReferralService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Customer Refer & Earn: a customer shares their code, a friend signs up with
 * it (or applies it soon after joining), and after the friend's first
 * qualifying delivered order both customer wallets are credited exactly once.
 * Fraud guards, caps, expiry and the admin rules / register are covered.
 */
class CustomerReferralTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['auth.registration.require_phone_otp' => false]);
        $this->travelTo(Carbon::parse('2026-12-05 12:00'));
    }

    public function test_signing_up_with_a_code_records_a_pending_referral_with_the_rule_snapshot(): void
    {
        $referrer = $this->customer('ASHA01', ['name' => 'Asha Rao']);

        $this->getJson('/api/v1/referral/code/asha01')
            ->assertOk()
            ->assertJsonPath('data.valid', true)
            ->assertJsonPath('data.referrer_name', 'Asha')
            ->assertJsonPath('data.referee_reward', '50.00');
        $this->getJson('/api/v1/referral/code/NOPE99')->assertOk()->assertJsonPath('data.valid', false);

        $this->postJson('/api/v1/auth/register', $this->signup(['referral_code' => ' asha01 ', 'device_id' => 'dev-new-1']))
            ->assertCreated();

        $referee = User::where('phone', '9123456780')->sole();
        $referral = Referral::sole();

        $this->assertSame($referrer->id, $referral->referrer_id);
        $this->assertSame($referee->id, $referral->referee_id);
        $this->assertSame($referrer->id, $referee->referred_by);
        $this->assertSame('dev-new-1', $referee->signup_device_id);
        $this->assertSame(Referral::STATUS_PENDING, $referral->status);
        $this->assertSame(Referral::SOURCE_SIGNUP, $referral->source);
        $this->assertSame('100.00', $referral->referrer_reward);
        $this->assertSame('50.00', $referral->referee_reward);
        $this->assertSame('100.00', $referral->min_order_amount);
        $this->assertSame('2027-01-04', $referral->expires_at->toDateString());
        $this->assertTrue(AuditLog::where('action', 'customer_referral.recorded')->exists());
    }

    public function test_an_unknown_code_is_rejected_before_the_account_is_created(): void
    {
        $this->postJson('/api/v1/auth/register', $this->signup(['referral_code' => 'NOPE99']))
            ->assertStatus(422)
            ->assertJsonPath('errors.referral_code.0', 'This referral code is not valid.');

        $this->assertFalse(User::where('phone', '9123456780')->exists());

        // A paused programme ignores codes instead of blocking sign-up.
        ReferralRule::customer()->update(['is_active' => false]);
        $this->postJson('/api/v1/auth/register', $this->signup(['referral_code' => 'NOPE99']))->assertCreated();
        $this->assertSame(0, Referral::count());
    }

    public function test_the_first_qualifying_delivered_order_credits_both_wallets_exactly_once(): void
    {
        $referrer = $this->customer('ASHA02');
        $referee = $this->customer(null);
        $referral = app(CustomerReferralService::class)->record($referee, 'ASHA02', Referral::SOURCE_SIGNUP, 'dev-b');

        // Below the minimum order value: does not count.
        $this->deliver($referee, 80);
        $this->assertSame(Referral::STATUS_PENDING, $referral->fresh()->status);

        $order = $this->deliver($referee, 250);
        $referral->refresh();

        $this->assertSame(Referral::STATUS_REWARDED, $referral->status);
        $this->assertSame($order->id, $referral->qualifying_order_id);
        $this->assertSame('100.00', $this->balance($referrer));
        $this->assertSame('50.00', $this->balance($referee));
        $this->assertSame(2, WalletTransaction::where('reference_type', Referral::class)->where('reference_id', $referral->id)->where('type', 'REFERRAL')->count());

        // More deliveries and an admin reward never pay twice.
        $this->deliver($referee, 300);
        app(CustomerReferralService::class)->reward($referral->fresh(), null, $this->admin());
        $this->assertSame('100.00', $this->balance($referrer));
        $this->assertSame('50.00', $this->balance($referee));
    }

    public function test_self_same_phone_and_same_device_referrals_never_pay(): void
    {
        $service = app(CustomerReferralService::class);
        $referrer = $this->customer('ASHA03', ['signup_device_id' => 'dev-asha']);

        // Own code.
        $this->expectValidation(fn () => $service->apply($referrer, 'ASHA03'), 'You cannot use your own referral code.');

        // Signed up on the referrer's device: recorded as rejected, no reward.
        $sameDevice = $this->customer(null);
        $blocked = $service->record($sameDevice, 'ASHA03', Referral::SOURCE_SIGNUP, 'dev-asha');
        $this->assertSame(Referral::STATUS_REJECTED, $blocked->status);
        $this->assertNull($sameDevice->fresh()->referred_by);

        // A device already used for one referral cannot earn another.
        $first = $this->customer(null);
        $this->assertSame(Referral::STATUS_PENDING, $service->record($first, 'ASHA03', Referral::SOURCE_SIGNUP, 'dev-shared')->status);
        $second = $this->customer(null);
        $this->assertSame(Referral::STATUS_REJECTED, $service->record($second, 'ASHA03', Referral::SOURCE_SIGNUP, 'dev-shared')->status);

        // Same phone number in another format.
        $twin = $this->customer(null, ['phone' => '91'.$referrer->phone]);
        $this->assertSame(Referral::STATUS_REJECTED, $service->record($twin, 'ASHA03', Referral::SOURCE_SIGNUP)->status);

        // Sharing a registered push device is caught when the order lands.
        UserDevice::create(['user_id' => $referrer->id, 'device_token' => 'push-1', 'device_type' => 'android']);
        UserDevice::create(['user_id' => $first->id, 'device_token' => 'push-1', 'device_type' => 'android']);
        $this->deliver($first, 250);

        $this->assertSame(Referral::STATUS_REJECTED, Referral::where('referee_id', $first->id)->value('status'));
        $this->assertSame(0, WalletTransaction::where('type', 'REFERRAL')->count());
        $this->deliver($sameDevice, 250);
        $this->assertSame(0, WalletTransaction::where('type', 'REFERRAL')->count());
    }

    public function test_two_customers_referring_each_other_only_pay_the_first_referral(): void
    {
        $service = app(CustomerReferralService::class);
        $asha = $this->customer('ASHA09');
        $ravi = $this->customer('RAVI09');

        $this->assertSame(Referral::STATUS_PENDING, $service->record($ravi, 'ASHA09', Referral::SOURCE_SIGNUP, 'dev-ravi')->status);

        // Asha, still new and without an order, tries Ravi's code back.
        $back = $service->apply($asha, 'RAVI09', 'dev-asha');
        $this->assertSame(Referral::STATUS_REJECTED, $back->status);
        $this->assertSame('The referrer was themselves referred by this customer.', $back->rejection_reason);
        $this->assertNull($asha->fresh()->referred_by);

        $this->deliver($ravi, 250);
        $this->deliver($asha, 250);

        $this->assertSame('100.00', $this->balance($asha));
        $this->assertSame('50.00', $this->balance($ravi));
        $this->assertSame(2, WalletTransaction::where('type', 'REFERRAL')->count());
    }

    public function test_a_code_can_be_applied_once_soon_after_joining_and_before_ordering(): void
    {
        $this->customer('ASHA04', ['name' => 'Asha Rao']);
        $newcomer = $this->customer(null);
        Sanctum::actingAs($newcomer);

        $this->getJson('/api/v1/referral')->assertOk()->assertJsonPath('data.can_apply_code', true);

        $this->postJson('/api/v1/referral/apply', ['referral_code' => 'asha04', 'device_id' => 'dev-x'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.referrer_name', 'Asha');
        $this->assertSame(Referral::SOURCE_APPLIED, Referral::sole()->source);

        $this->postJson('/api/v1/referral/apply', ['referral_code' => 'ASHA04'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'A referral code has already been applied to your account.');
        $this->getJson('/api/v1/referral')
            ->assertJsonPath('data.can_apply_code', false)
            ->assertJsonPath('data.referred_by.name', 'Asha')
            ->assertJsonPath('data.referred_by.status', 'pending');

        // After ordering, or once the apply window has passed: not allowed.
        $ordered = $this->customer(null);
        $this->deliver($ordered, 250);
        Sanctum::actingAs($ordered);
        $this->postJson('/api/v1/referral/apply', ['referral_code' => 'ASHA04'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Referral codes can only be applied before your first order.');

        $old = $this->customer(null, ['created_at' => now()->subDays(10)]);
        Sanctum::actingAs($old);
        $this->postJson('/api/v1/referral/apply', ['referral_code' => 'ASHA04'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Referral codes can only be applied within 7 days of joining.');
    }

    public function test_caps_stop_the_referrer_earning_but_still_reward_the_friend(): void
    {
        ReferralRule::customer()->update(['max_rewards_per_referrer' => 1]);
        $service = app(CustomerReferralService::class);
        $referrer = $this->customer('ASHA05');

        $first = $this->customer(null);
        $second = $this->customer(null);
        $service->record($first, 'ASHA05', Referral::SOURCE_SIGNUP);
        $service->record($second, 'ASHA05', Referral::SOURCE_SIGNUP);

        $this->deliver($first, 250);
        $this->deliver($second, 250);

        $capped = Referral::where('referee_id', $second->id)->sole();
        $this->assertSame(Referral::STATUS_REWARDED, $capped->status);
        $this->assertTrue($capped->referrer_capped);
        $this->assertSame('0.00', $capped->referrer_reward);
        $this->assertSame('100.00', $this->balance($referrer));
        $this->assertSame('50.00', $this->balance($second));

        // A rupee cap pays only what is left.
        ReferralRule::customer()->update(['max_rewards_per_referrer' => null, 'max_earnings_per_referrer' => 130]);
        $third = $this->customer(null);
        $service->record($third, 'ASHA05', Referral::SOURCE_SIGNUP);
        $this->deliver($third, 250);
        $this->assertSame('130.00', $this->balance($referrer));
    }

    public function test_pending_referrals_expire_after_the_window_and_late_orders_do_not_pay(): void
    {
        $this->customer('ASHA06');
        $referee = $this->customer(null);
        $referral = app(CustomerReferralService::class)->record($referee, 'ASHA06', Referral::SOURCE_SIGNUP);

        $this->travel(31)->days();
        $this->artisan('referrals:expire-customer')->assertSuccessful();

        $this->assertSame(Referral::STATUS_EXPIRED, $referral->fresh()->status);
        $this->deliver($referee, 250);
        $this->assertSame(0, WalletTransaction::where('type', 'REFERRAL')->count());
        $this->assertTrue(AuditLog::where('action', 'customer_referral.expired')->exists());
    }

    public function test_the_customer_sees_code_share_links_rules_and_friends_without_their_contact_details(): void
    {
        $referrer = $this->customer(null);
        Sanctum::actingAs($referrer);

        $code = $this->getJson('/api/v1/referral')
            ->assertOk()
            ->assertJsonPath('data.rule.referrer_reward', '100.00')
            ->assertJsonPath('data.rule.min_order_amount', '100.00')
            ->assertJsonPath('data.total_referrals', 0)
            ->json('data.referral_code');
        $this->assertNotEmpty($code);

        $friend = $this->customer(null, ['name' => 'Ravi Kumar Das']);
        app(CustomerReferralService::class)->record($friend, $code, Referral::SOURCE_SIGNUP);

        $response = $this->getJson('/api/v1/referral')
            ->assertOk()
            ->assertJsonPath('data.share_url', 'https://new.vooket.com/?ref='.$code)
            ->assertJsonPath('data.app_link', 'vooket://auth/register?ref='.$code)
            ->assertJsonPath('data.pending_referrals', 1)
            ->assertJsonPath('data.pending_amount', '100.00')
            ->assertJsonPath('data.referrals.0.friend_name', 'Ravi')
            ->assertJsonPath('data.referrals.0.status', 'pending');

        $this->assertStringContainsString($code, $response->json('data.share_message'));
        $this->assertStringContainsString('₹50', $response->json('data.share_message'));
        $this->assertStringNotContainsString($friend->phone, $response->getContent());

        $this->deliver($friend, 250);
        $this->getJson('/api/v1/referral')
            ->assertJsonPath('data.referrals.0.status', 'credited')
            ->assertJsonPath('data.total_earned', '100.00');
    }

    public function test_admin_configures_rules_and_reviews_customer_referrals(): void
    {
        $this->customer('ASHA07');
        $referee = $this->customer(null);
        $referral = app(CustomerReferralService::class)->record($referee, 'ASHA07', Referral::SOURCE_SIGNUP);
        Sanctum::actingAs($this->admin());

        $this->getJson('/api/v1/admin/referrals/customers/rules')->assertOk()->assertJsonPath('data.window_days', 30);
        $this->putJson('/api/v1/admin/referrals/customers/rules', [
            'is_active' => true,
            'referrer_reward' => 150,
            'referee_reward' => 75,
            'min_orders_for_reward' => 1,
            'min_order_amount_threshold' => 199,
            'window_days' => 45,
            'apply_within_days' => 3,
            'max_rewards_per_referrer' => 20,
            'max_earnings_per_referrer' => null,
        ])->assertOk()
            ->assertJsonPath('data.referrer_reward', '150.00')
            ->assertJsonPath('data.max_rewards_per_referrer', 20)
            ->assertJsonPath('data.max_earnings_per_referrer', null);
        $this->putJson('/api/v1/admin/referrals/customers/rules', ['is_active' => true, 'referrer_reward' => -1])->assertStatus(422);
        $this->assertTrue(AuditLog::where('action', 'customer_referral_rule.updated')->exists());

        // The pending referral keeps the amounts it was recorded with.
        $this->assertSame('100.00', $referral->fresh()->referrer_reward);

        $this->getJson('/api/v1/admin/referrals/customers?status=pending')
            ->assertOk()
            ->assertJsonPath('meta.summary.pending', 1)
            ->assertJsonPath('data.0.id', $referral->id)
            ->assertJsonPath('data.0.referee.id', $referee->id);

        $url = "/api/v1/admin/referrals/customers/{$referral->id}/review";
        $this->postJson($url, ['action' => 'reject'])->assertStatus(422);
        $this->postJson($url, ['action' => 'reject', 'reason' => 'Fake account'])->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->postJson($url, ['action' => 'reward'])->assertStatus(422);
        $this->postJson($url, ['action' => 'restore'])->assertOk()->assertJsonPath('data.status', 'pending');
        $this->postJson($url, ['action' => 'reward'])->assertOk()->assertJsonPath('data.status', 'rewarded');
        $this->assertSame('50.00', $this->balance($referee));
        $this->postJson('/api/v1/admin/referrals/customers/999999/review', ['action' => 'restore'])->assertNotFound();
    }

    public function test_admin_endpoints_need_the_referrals_permission(): void
    {
        Sanctum::actingAs($this->customer(null));
        $this->getJson('/api/v1/admin/referrals/customers')->assertForbidden();

        Sanctum::actingAs($this->limitedAdmin(['referrals.view']));
        $this->getJson('/api/v1/admin/referrals/customers')->assertOk();
        $this->getJson('/api/v1/admin/referrals/customers/rules')->assertOk();
        $this->putJson('/api/v1/admin/referrals/customers/rules', [
            'is_active' => false, 'referrer_reward' => 0, 'referee_reward' => 0, 'min_orders_for_reward' => 1,
            'min_order_amount_threshold' => 0, 'window_days' => 1, 'apply_within_days' => 0,
        ])->assertForbidden();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function customer(?string $code, array $attributes = []): User
    {
        return User::factory()->create($attributes + [
            'user_type' => 'customer',
            'is_active' => true,
            'referral_code' => $code,
            'phone' => '98'.random_int(10000000, 99999999),
        ]);
    }

    private function deliver(User $customer, float $total): Order
    {
        $order = Order::create([
            'order_number' => 'ORD_'.Str::upper(Str::random(8)),
            'user_id' => $customer->id,
            'order_type' => 'food',
            'payment_status' => 'paid',
            'payment_method' => 'online',
            'subtotal' => $total,
            'delivery_fee' => 0,
            'total_amount' => $total,
            'status' => 'OUT_FOR_DELIVERY',
        ]);
        $order->update(['status' => 'DELIVERED', 'delivered_at' => now()]);

        return $order;
    }

    private function balance(User $user): string
    {
        $wallet = Wallet::where('user_id', $user->id)->where('wallet_type', 'customer')->first();

        return number_format((float) ($wallet?->balance ?? 0), 2, '.', '');
    }

    private function expectValidation(\Closure $call, string $message): void
    {
        try {
            $call();
            $this->fail('Expected a validation error.');
        } catch (ValidationException $e) {
            $this->assertSame($message, $e->errors()['referral_code'][0]);
        }
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function signup(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Ravi Das',
            'phone' => '9123456780',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ];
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
