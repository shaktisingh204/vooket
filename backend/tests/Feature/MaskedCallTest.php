<?php

namespace Tests\Feature;

use App\Models\DeliveryPartner;
use App\Models\MaskedCallSession;
use App\Models\Order;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\Vendor;
use App\Models\Zone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * R4-11: covers the customer-facing /orders/{order}/call endpoint, the
 * Exotel StatusCallback webhook, admin index masking and the per-order
 * rate-limit guard.
 */
class MaskedCallTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.masked_call.provider' => 'exotel',
            'services.exotel.sid' => 'test-sid',
            'services.exotel.api_key' => 'test-key',
            'services.exotel.api_token' => 'test-token',
            'services.exotel.caller_id' => '+91080XXXXXXX',
            'exotel.webhook_signing_key' => 'test-signing-key',
        ]);

        // Clear the per-order rate-limit buckets so tests don't leak state.
        RateLimiter::clear('masked-call:order:'.PHP_INT_MAX);
    }

    public function test_customer_can_initiate_masked_call_to_vendor(): void
    {
        Http::fake([
            'api.exotel.com/*' => Http::response([
                'Call' => ['Sid' => 'call-sid-abc'],
            ], 200),
        ]);

        [$customer, $vendor, $partner, $order] = $this->orderWithParties();

        Sanctum::actingAs($customer);

        $response = $this->postJson("/api/v1/orders/{$order->id}/call", ['target' => 'vendor']);

        $response->assertOk()
            ->assertJsonPath('data.proxy_number', '+91080XXXXXXX')
            ->assertJsonPath('data.session_id', 'call-sid-abc')
            ->assertJsonMissingPath('data.caller_number')
            ->assertJsonMissingPath('data.callee_number');

        $this->assertNotNull($response->json('data.expires_at'));

        Http::assertSent(function ($request) use ($customer, $vendor) {
            if (! Str::contains($request->url(), 'api.exotel.com')) {
                return false;
            }
            $body = $request->body();
            parse_str($body, $form);

            return ($form['From'] ?? null) === $customer->phone
                && ($form['To'] ?? null) === $vendor->user->phone
                && ($form['CallerId'] ?? null) === '+91080XXXXXXX';
        });

        $session = MaskedCallSession::first();
        $this->assertNotNull($session);
        $this->assertSame($order->id, $session->order_id);
        $this->assertSame($customer->id, $session->caller_user_id);
        $this->assertSame($vendor->user->id, $session->callee_user_id);
        $this->assertSame('call-sid-abc', $session->provider_session_id);
        // Real phone numbers persisted server-side but hidden on the model.
        $this->assertSame($customer->phone, $session->caller_number);
        $this->assertSame($vendor->user->phone, $session->callee_number);
        $this->assertArrayNotHasKey('caller_number', $session->toArray());
        $this->assertArrayNotHasKey('callee_number', $session->toArray());

        $this->assertNotNull($partner); // partner is still on the order
    }

    public function test_non_participant_user_receives_403(): void
    {
        Http::fake();
        [$customer, , , $order] = $this->orderWithParties();
        $outsider = User::factory()->create(['user_type' => 'customer', 'phone' => $this->phone()]);

        Sanctum::actingAs($outsider);

        $this->postJson("/api/v1/orders/{$order->id}/call", ['target' => 'vendor'])
            ->assertStatus(403);

        $this->assertDatabaseCount('masked_call_sessions', 0);
        $this->assertNotNull($customer);
    }

    public function test_admin_index_hides_real_phone_numbers(): void
    {
        [$customer, $vendor] = $this->orderWithParties();
        MaskedCallSession::create([
            'order_id' => null,
            'caller_user_id' => $customer->id,
            'callee_user_id' => $vendor->user->id,
            'provider' => 'exotel',
            'provider_session_id' => 'sid-1',
            'proxy_number' => '+91080XXXXXXX',
            'caller_number' => $customer->phone,
            'callee_number' => $vendor->user->phone,
            'status' => MaskedCallSession::STATUS_INITIATED,
        ]);

        Sanctum::actingAs($this->admin(['masked_calls.view', 'live_map.view']), ['*']);

        $data = $this->getJson('/api/v1/admin/masked-calls')->assertOk()->json('data.sessions.data');

        $this->assertCount(1, $data);
        $this->assertArrayNotHasKey('caller_number', $data[0]);
        $this->assertArrayNotHasKey('callee_number', $data[0]);
        $this->assertSame('sid-1', $data[0]['provider_session_id']);
    }

    public function test_exotel_webhook_updates_status_and_duration(): void
    {
        [$customer, $vendor] = $this->orderWithParties();
        $session = MaskedCallSession::create([
            'caller_user_id' => $customer->id,
            'callee_user_id' => $vendor->user->id,
            'provider' => 'exotel',
            'provider_session_id' => 'call-sid-xyz',
            'proxy_number' => '+91080XXXXXXX',
            'caller_number' => $customer->phone,
            'callee_number' => $vendor->user->phone,
            'status' => MaskedCallSession::STATUS_INITIATED,
        ]);

        $this->postJson('/api/v1/webhooks/exotel/calls', [
            'CallSid' => 'call-sid-xyz',
            'Status' => 'completed',
            'DialCallDuration' => 42,
        ], [
            'X-Exotel-Signature' => 'test-signing-key',
        ])->assertOk();

        $session->refresh();
        $this->assertSame(MaskedCallSession::STATUS_COMPLETED, $session->status);
        $this->assertSame(42, $session->duration_seconds);
        $this->assertNotNull($session->ended_at);
    }

    public function test_rate_limit_returns_429_on_sixth_initiation(): void
    {
        Http::fake([
            'api.exotel.com/*' => Http::response(['Call' => ['Sid' => 'sid']], 200),
        ]);

        [$customer, , , $order] = $this->orderWithParties();
        Sanctum::actingAs($customer);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson("/api/v1/orders/{$order->id}/call", ['target' => 'vendor'])
                ->assertOk();
        }

        $this->postJson("/api/v1/orders/{$order->id}/call", ['target' => 'vendor'])
            ->assertStatus(429);
    }

    /**
     * Build an order with a customer, vendor-user and delivery-partner-user
     * so every "participant" permutation can be exercised by a test.
     *
     * @return array{0: User, 1: Vendor, 2: DeliveryPartner, 3: Order}
     */
    private function orderWithParties(): array
    {
        $zone = Zone::create([
            'name' => 'Central',
            'code' => 'ZONE-'.Str::upper(Str::random(6)),
            'type' => 'multi',
            'country' => 'IN',
            'food_enabled' => true,
            'grocery_enabled' => true,
            'ride_enabled' => true,
            'priority' => 1,
            'center_latitude' => 20.30,
            'center_longitude' => 85.82,
            'radius_km' => 10,
            'is_active' => true,
        ]);

        $customer = User::factory()->create(['user_type' => 'customer', 'phone' => $this->phone()]);
        $vendorUser = User::factory()->create(['user_type' => 'vendor', 'phone' => $this->phone(), 'is_active' => true]);
        $vendor = Vendor::create([
            'user_id' => $vendorUser->id,
            'business_name' => 'Call Kitchen',
            'owner_name' => 'Owner',
            'phone' => $this->phone(),
            'vendor_type' => 'restaurant',
            'status' => 'approved',
            'is_active' => true,
            'latitude' => 20.30,
            'longitude' => 85.82,
        ]);

        $partnerUser = User::factory()->create(['user_type' => 'delivery_partner', 'phone' => $this->phone()]);
        $partner = DeliveryPartner::create([
            'user_id' => $partnerUser->id,
            'status' => 'approved',
            'service_type' => 'food',
            'current_zone_id' => $zone->id,
            'is_online' => true,
            'latitude' => 20.30,
            'longitude' => 85.82,
            'last_location_at' => now(),
        ]);

        $order = Order::create([
            'order_number' => 'ORD_'.Str::upper(Str::random(8)),
            'idempotency_key' => 'idem-'.uniqid('', true),
            'user_id' => $customer->id,
            'vendor_id' => $vendor->id,
            'order_type' => 'food',
            'status' => 'OUT_FOR_DELIVERY',
            'payment_status' => 'paid',
            'payment_method' => 'online',
            'subtotal' => 200,
            'delivery_fee' => 40,
            'total_amount' => 240,
            'drop_zone_id' => $zone->id,
            'delivery_partner_id' => $partner->id,
            'delivery_address_snapshot' => ['latitude' => 20.35, 'longitude' => 85.85, 'address_line_1' => '1 Main Road', 'city' => 'Bhubaneswar'],
        ]);

        return [$customer, $vendor, $partner, $order];
    }

    private function phone(): string
    {
        return '98'.random_int(10000000, 99999999);
    }

    /**
     * @param  list<string>  $slugs
     */
    private function admin(array $slugs): User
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
