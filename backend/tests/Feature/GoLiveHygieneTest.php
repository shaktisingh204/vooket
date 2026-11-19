<?php

namespace Tests\Feature;

use App\Exceptions\OnlinePaymentUnavailableException;
use App\Infrastructure\Providers\Payments\MockPaymentProvider;
use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Models\IntegrationSetting;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Permission;
use App\Models\Refund;
use App\Models\Role;
use App\Models\User;
use App\Models\VehicleType;
use App\Models\Wallet;
use App\Services\RefundService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\ConfiguresGoLiveIntegrations;
use Tests\TestCase;

/**
 * Go-live hygiene: a mock payment gateway must never be usable, or silent, in
 * production.
 */
class GoLiveHygieneTest extends TestCase
{
    use ConfiguresGoLiveIntegrations, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
    }

    public function test_health_check_fails_in_production_when_payments_fall_back_to_mock(): void
    {
        $this->goProduction(mode: 'live');

        $this->get('/up')->assertStatus(500);

        $this->artisan('go-live:check')
            ->expectsOutputToContain('Go-live check FAILED')
            ->assertFailed();
    }

    public function test_health_check_passes_in_production_with_a_real_gateway(): void
    {
        $this->goProduction(mode: 'live');
        $this->configureRazorpay();
        $this->configureGoLiveIntegrations();

        $this->get('/up')->assertOk();
        $this->artisan('go-live:check')->assertSuccessful();

        $this->getJson('/api/v1/app-config')
            ->assertOk()
            ->assertJsonPath('data.payments.online_available', true);
    }

    public function test_third_party_mock_mode_blocks_go_live_even_with_cash_only_acknowledged(): void
    {
        $this->goProduction(mode: 'mock');
        config(['integrations.go_live.allow_cash_only' => true]);

        $this->get('/up')->assertStatus(500);
    }

    public function test_cash_only_launch_passes_health_but_keeps_online_payment_off(): void
    {
        $this->goProduction(mode: 'live');
        config(['integrations.go_live.allow_cash_only' => true]);
        $this->configureGoLiveIntegrations();

        $this->get('/up')->assertOk();

        $this->getJson('/api/v1/app-config')
            ->assertOk()
            ->assertJsonPath('data.payments.online_available', false);

        Sanctum::actingAs($this->customer(), ['*']);

        $this->postJson('/api/v1/wallet/topup', ['amount' => 250, 'payment_method' => 'upi'])
            ->assertStatus(422)
            ->assertJsonPath('errors.reason.0', OnlinePaymentUnavailableException::REASON);
    }

    public function test_online_orders_rides_and_topups_are_refused_in_production_without_a_gateway(): void
    {
        $this->goProduction(mode: 'live');

        $this->getJson('/api/v1/app-config')
            ->assertOk()
            ->assertJsonPath('data.payments.online_available', false);

        Sanctum::actingAs($this->customer(), ['*']);

        $this->postJson('/api/v1/orders', ['order_type' => 'food', 'payment_method' => 'online'])
            ->assertStatus(422)
            ->assertJsonPath('errors.reason.0', OnlinePaymentUnavailableException::REASON);

        $this->postJson('/api/v1/wallet/topup', ['amount' => 250, 'payment_method' => 'upi'])
            ->assertStatus(422)
            ->assertJsonPath('message', (new OnlinePaymentUnavailableException)->getMessage())
            ->assertJsonPath('errors.reason.0', OnlinePaymentUnavailableException::REASON);

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_online_rides_are_refused_in_production_without_a_gateway(): void
    {
        $this->goProduction(mode: 'live');
        $vehicleType = VehicleType::factory()->create();

        Sanctum::actingAs($this->customer(), ['*']);

        $this->postJson('/api/v1/rides', [
            'pickup_latitude' => 12.9716,
            'pickup_longitude' => 77.5946,
            'destination_latitude' => 12.9352,
            'destination_longitude' => 77.6245,
            'vehicle_type_id' => $vehicleType->id,
            'payment_method' => 'online',
        ])
            ->assertStatus(422)
            ->assertJsonPath('errors.reason.0', OnlinePaymentUnavailableException::REASON);

        $this->assertDatabaseCount('rides', 0);
    }

    public function test_driver_and_partner_wallet_top_ups_are_refused_in_production_without_a_gateway(): void
    {
        $this->goProduction(mode: 'live');

        $driverUser = User::factory()->create(['user_type' => 'driver', 'is_active' => true]);
        $driverUser->roles()->attach(Role::firstOrCreate(['slug' => 'driver'], ['name' => 'Driver']));
        Driver::factory()->create(['user_id' => $driverUser->id]);

        Sanctum::actingAs($driverUser, ['*']);
        $this->postJson('/api/v1/driver/wallet/topup', ['amount' => 300, 'payment_method' => 'upi'])
            ->assertStatus(422)
            ->assertJsonPath('errors.reason.0', OnlinePaymentUnavailableException::REASON);

        $partnerUser = User::factory()->create(['user_type' => 'delivery_partner', 'is_active' => true]);
        $partnerUser->roles()->attach(Role::firstOrCreate(['slug' => 'delivery_partner'], ['name' => 'Delivery Partner']));
        DeliveryPartner::create(['user_id' => $partnerUser->id, 'status' => 'approved', 'service_type' => 'food']);

        Sanctum::actingAs($partnerUser, ['*']);
        $this->postJson('/api/v1/delivery-partner/wallet/topup', ['amount' => 300, 'payment_method' => 'upi'])
            ->assertStatus(422)
            ->assertJsonPath('errors.reason.0', OnlinePaymentUnavailableException::REASON);

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_a_refund_to_the_original_method_is_never_completed_by_the_mock_gateway_in_production(): void
    {
        $refund = $this->makeGatewayRefund();
        $this->goProduction(mode: 'live');

        try {
            app(RefundService::class)->process($refund);
            $this->fail('A refund through the mock gateway must be refused in production.');
        } catch (OnlinePaymentUnavailableException $e) {
            $this->assertStringContainsString('refund', $e->getMessage());
        }

        $fresh = $refund->fresh();
        $this->assertSame('APPROVED', $fresh->status, 'The refund stays queued for a retry.');
        $this->assertNull($fresh->provider_reference);
        $this->assertSame('SUCCESS', $refund->payment->fresh()->status);

        // A refund to the wallet needs no gateway and still completes.
        $walletRefund = $this->makeGatewayRefund(['meta' => ['destination' => 'wallet']]);
        $this->assertSame('COMPLETED', app(RefundService::class)->process($walletRefund)->status);
    }

    public function test_a_mock_signature_cannot_credit_a_wallet_in_production(): void
    {
        $customer = $this->customer();
        Sanctum::actingAs($customer, ['*']);

        // A mock intent created before go-live (local/testing allows it).
        $intent = $this->postJson('/api/v1/wallet/topup', ['amount' => 250, 'payment_method' => 'upi'])
            ->assertStatus(201)
            ->json('data');

        $this->goProduction(mode: 'live');

        $this->postJson('/api/v1/wallet/verify-payment', [
            'payment_number' => $intent['payment_number'],
            'provider_order_id' => $intent['provider_order_id'],
            'provider_payment_id' => MockPaymentProvider::paymentIdForOrder($intent['provider_order_id']),
            'signature' => 'mock',
        ])
            ->assertStatus(422)
            ->assertJsonPath('errors.reason.0', OnlinePaymentUnavailableException::REASON);

        $this->assertDatabaseHas('payments', ['payment_number' => $intent['payment_number'], 'status' => 'INITIATED']);
        $this->assertSame(0.0, (float) Wallet::where('user_id', $customer->id)->value('balance'));
    }

    public function test_mock_gateway_stays_usable_in_local_and_testing(): void
    {
        Sanctum::actingAs($this->customer(), ['*']);

        $this->getJson('/api/v1/app-config')->assertJsonPath('data.payments.online_available', true);
        $this->postJson('/api/v1/wallet/topup', ['amount' => 250, 'payment_method' => 'upi'])
            ->assertStatus(201)
            ->assertJsonPath('data.mock', true);
        $this->get('/up')->assertOk();
    }

    public function test_admin_integrations_flag_the_payment_blocker_and_report_go_live_status(): void
    {
        $this->goProduction(mode: 'live');
        $this->configureGoLiveIntegrations();
        $admin = $this->admin(['integrations.view']);

        $list = $this->actingAs($admin, 'sanctum')->getJson('/api/v1/admin/integrations')->assertOk();
        $payments = collect($list->json('data'))->firstWhere('service', 'payments');
        $this->assertNotNull($payments['go_live_blocker']);
        $this->assertNull(collect($list->json('data'))->firstWhere('service', 'maps')['go_live_blocker']);

        $this->getJson('/api/v1/admin/integrations/go-live')
            ->assertOk()
            ->assertJsonPath('data.ready', false)
            ->assertJsonPath('data.production', true)
            ->assertJsonPath('data.online_payments_available', false)
            ->assertJsonPath('data.checks.0.key', 'payments')
            ->assertJsonPath('data.checks.0.status', 'critical');
    }

    public function test_go_live_report_requires_the_integrations_permission(): void
    {
        $this->goProduction(mode: 'live');

        $this->actingAs($this->admin([]), 'sanctum')
            ->getJson('/api/v1/admin/integrations/go-live')
            ->assertForbidden();
    }

    private function goProduction(string $mode): void
    {
        $this->app['env'] = 'production';
        config(['integrations.mode' => $mode]);
        Cache::flush();
    }

    private function configureRazorpay(): void
    {
        IntegrationSetting::create([
            'service' => 'payments',
            'provider' => 'razorpay',
            'environment' => 'test',
            'is_enabled' => true,
            'credentials' => ['key_id' => 'rzp_test_PublicKeyId', 'key_secret' => 'rzp_test_SecretKey'],
        ]);

        Cache::flush();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeGatewayRefund(array $overrides = []): Refund
    {
        $customer = $this->customer();
        $suffix = Str::upper(Str::random(6));

        $order = Order::create([
            'order_number' => 'ORD_'.$suffix,
            'user_id' => $customer->id,
            'order_type' => 'food',
            'status' => 'CANCELLED',
            'payment_status' => 'paid',
            'payment_method' => 'online',
            'subtotal' => 200,
            'delivery_fee' => 40,
            'total_amount' => 240,
        ]);

        $payment = Payment::create([
            'payment_number' => 'PAY_'.$suffix,
            'user_id' => $customer->id,
            'payable_type' => Order::class,
            'payable_id' => $order->id,
            'amount' => 240,
            'amount_paise' => 24000,
            'currency' => 'INR',
            'method' => 'card',
            'gateway' => 'razorpay',
            'provider_payment_id' => 'pay_'.$suffix,
            'status' => 'SUCCESS',
            'paid_at' => now(),
            'idempotency_key' => 'PG_'.$suffix,
        ]);

        return Refund::create(array_merge([
            'refund_number' => 'RF_'.$suffix,
            'payment_id' => $payment->id,
            'user_id' => $customer->id,
            'refundable_type' => Order::class,
            'refundable_id' => $order->id,
            'amount' => 240,
            'currency' => 'INR',
            'reason' => 'Order cancelled',
            'status' => 'APPROVED',
            'idempotency_key' => 'RF_'.$suffix,
            'meta' => ['destination' => 'original_payment'],
        ], $overrides));
    }

    private function customer(): User
    {
        return User::factory()->create(['user_type' => 'customer', 'is_active' => true]);
    }

    /**
     * @param  list<string>  $permissions
     */
    private function admin(array $permissions): User
    {
        $role = Role::updateOrCreate(['slug' => 'operations_admin'], ['name' => 'Operations Admin', 'is_system' => true]);
        foreach ($permissions as $slug) {
            Permission::updateOrCreate(['slug' => $slug], ['name' => $slug, 'module' => 'integrations']);
        }
        $role->permissions()->sync(Permission::whereIn('slug', $permissions)->pluck('id'));

        $admin = User::factory()->create(['user_type' => 'admin', 'is_active' => true]);
        $admin->roles()->sync([$role->id]);

        return $admin;
    }
}
