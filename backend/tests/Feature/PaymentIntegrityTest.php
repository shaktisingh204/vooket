<?php

namespace Tests\Feature;

use App\Infrastructure\Providers\Payments\MockPaymentProvider;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\Role;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PaymentIntegrityTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_the_orders_customer_can_initiate_payment(): void
    {
        $owner = $this->customer();
        $order = $this->order($owner);

        Sanctum::actingAs($this->customer(), ['*']);

        $this->initiate($order)->assertStatus(422)->assertJsonPath('success', false);
        $this->assertSame(0, Payment::count());
    }

    public function test_cancelled_order_cannot_be_paid(): void
    {
        $customer = $this->customer();
        $order = $this->order($customer, ['status' => 'CANCELLED']);

        Sanctum::actingAs($customer, ['*']);

        $this->initiate($order)->assertStatus(422);
        $this->assertSame(0, Payment::count());
    }

    public function test_already_paid_order_cannot_be_paid_again(): void
    {
        $customer = $this->customer();
        $order = $this->order($customer);

        Sanctum::actingAs($customer, ['*']);
        $this->pay($order);

        $this->initiate($order)->assertStatus(422);
        $this->assertSame(1, Payment::count());
    }

    public function test_customer_paying_order_marks_it_paid(): void
    {
        $customer = $this->customer();
        $order = $this->order($customer);

        Sanctum::actingAs($customer, ['*']);
        $this->pay($order)->assertOk()->assertJsonPath('data.status', 'SUCCESS');

        $this->assertDatabaseHas('orders', ['id' => $order->id, 'payment_status' => 'paid']);
    }

    public function test_another_customer_cannot_verify_a_payment(): void
    {
        $customer = $this->customer();
        $order = $this->order($customer);

        Sanctum::actingAs($customer, ['*']);
        $init = $this->initiate($order)->assertStatus(201);

        Sanctum::actingAs($this->customer(), ['*']);
        $this->verify($init->json('data.payment_number'), $init->json('data.provider_order_id'))->assertStatus(422);

        $this->assertDatabaseHas('payments', ['payment_number' => $init->json('data.payment_number'), 'status' => 'INITIATED']);
    }

    public function test_verify_rejects_a_provider_order_from_another_checkout(): void
    {
        $customer = $this->customer();
        $expensive = $this->order($customer, ['total_amount' => 900]);
        $cheap = $this->order($customer, ['total_amount' => 50]);

        Sanctum::actingAs($customer, ['*']);
        $expensiveInit = $this->initiate($expensive)->assertStatus(201);
        $cheapInit = $this->initiate($cheap)->assertStatus(201);

        // Pay the cheap checkout, then try to settle the expensive one with it.
        $this->verify($expensiveInit->json('data.payment_number'), $cheapInit->json('data.provider_order_id'))
            ->assertStatus(422);

        $this->assertDatabaseHas('payments', ['payment_number' => $expensiveInit->json('data.payment_number'), 'status' => 'INITIATED']);
        $this->assertDatabaseHas('orders', ['id' => $expensive->id, 'payment_status' => 'pending']);
    }

    public function test_repeated_initiation_reuses_the_open_checkout(): void
    {
        $customer = $this->customer();
        $order = $this->order($customer);

        Sanctum::actingAs($customer, ['*']);
        $first = $this->initiate($order)->assertStatus(201);
        $second = $this->initiate($order)->assertStatus(201);

        $this->assertSame($first->json('data.payment_number'), $second->json('data.payment_number'));
        $this->assertSame(1, Payment::count());
    }

    public function test_webhook_after_verify_does_not_capture_twice(): void
    {
        $customer = $this->customer();
        $order = $this->order($customer);

        Sanctum::actingAs($customer, ['*']);
        $init = $this->initiate($order)->assertStatus(201);
        $providerOrderId = $init->json('data.provider_order_id');
        $this->verify($init->json('data.payment_number'), $providerOrderId)->assertOk();

        $this->webhook($providerOrderId, MockPaymentProvider::paymentIdForOrder($providerOrderId), 23000)->assertOk();

        $this->assertSame(1, Payment::count());
        $this->assertSame(0, Refund::count());
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'payment_status' => 'paid']);
    }

    public function test_second_capture_on_the_same_checkout_is_auto_refunded(): void
    {
        $customer = $this->customer();
        $order = $this->order($customer);

        Sanctum::actingAs($customer, ['*']);
        $init = $this->initiate($order)->assertStatus(201);
        $providerOrderId = $init->json('data.provider_order_id');
        $this->verify($init->json('data.payment_number'), $providerOrderId)->assertOk();

        $this->webhook($providerOrderId, 'pay_second_attempt_1', 23000)->assertOk();

        $original = Payment::where('payment_number', $init->json('data.payment_number'))->first();
        $duplicate = Payment::where('provider_payment_id', 'pay_second_attempt_1')->first();

        $this->assertNotNull($duplicate);
        $this->assertSame($original->id, (int) $duplicate->duplicate_of_payment_id);
        $this->assertSame('REFUNDED', $duplicate->status);
        $this->assertSame('SUCCESS', $original->status);
        $this->assertDatabaseHas('refunds', ['payment_id' => $duplicate->id, 'status' => 'COMPLETED']);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'payment_status' => 'paid']);

        // Replaying the same webhook must not refund again.
        $this->webhook($providerOrderId, 'pay_second_attempt_1', 23000, 2)->assertOk();
        $this->assertSame(1, Refund::count());
    }

    public function test_two_checkouts_captured_for_one_order_refund_the_second(): void
    {
        $customer = $this->customer();
        $order = $this->order($customer);

        Sanctum::actingAs($customer, ['*']);
        $first = $this->initiate($order, ['idempotency_key' => 'checkout-a'])->assertStatus(201);
        $second = $this->initiate($order, ['idempotency_key' => 'checkout-b'])->assertStatus(201);

        $this->verify($first->json('data.payment_number'), $first->json('data.provider_order_id'))->assertOk();
        $this->verify($second->json('data.payment_number'), $second->json('data.provider_order_id'))->assertOk();

        $secondPayment = Payment::where('payment_number', $second->json('data.payment_number'))->first();
        $firstPayment = Payment::where('payment_number', $first->json('data.payment_number'))->first();

        $this->assertSame('SUCCESS', $firstPayment->status);
        $this->assertSame($firstPayment->id, (int) $secondPayment->duplicate_of_payment_id);
        $this->assertSame('REFUNDED', $secondPayment->status);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'payment_status' => 'paid']);
    }

    public function test_capture_for_an_order_cancelled_meanwhile_is_refunded(): void
    {
        $customer = $this->customer();
        $order = $this->order($customer);

        Sanctum::actingAs($customer, ['*']);
        $init = $this->initiate($order)->assertStatus(201);
        $order->update(['status' => 'CANCELLED']);

        $this->verify($init->json('data.payment_number'), $init->json('data.provider_order_id'))->assertOk();

        $payment = Payment::where('payment_number', $init->json('data.payment_number'))->first();
        $this->assertSame('REFUNDED', $payment->status);
        $this->assertDatabaseHas('refunds', ['payment_id' => $payment->id, 'status' => 'COMPLETED']);
    }

    public function test_idempotency_header_replays_payment_initiation(): void
    {
        $customer = $this->customer();
        $order = $this->order($customer);

        Sanctum::actingAs($customer, ['*']);
        $headers = ['Idempotency-Key' => 'pay-key-123'];

        $first = $this->initiate($order, [], $headers)->assertStatus(201);
        $replay = $this->initiate($order, [], $headers)->assertStatus(201)->assertHeader('Idempotent-Replayed', 'true');

        $this->assertSame($first->json('data.payment_number'), $replay->json('data.payment_number'));
        $this->assertSame(1, Payment::count());
    }

    public function test_idempotency_header_with_different_payload_is_rejected(): void
    {
        $customer = $this->customer();
        $order = $this->order($customer);

        Sanctum::actingAs($customer, ['*']);
        $headers = ['Idempotency-Key' => 'pay-key-456'];

        $this->initiate($order, [], $headers)->assertStatus(201);
        $this->initiate($order, ['payment_method' => 'card'], $headers)->assertStatus(422);

        $this->assertSame(1, Payment::count());
    }

    public function test_idempotency_key_is_scoped_per_user(): void
    {
        $alice = $this->customer();
        $bob = $this->customer();
        $aliceOrder = $this->order($alice);
        $bobOrder = $this->order($bob);
        $headers = ['Idempotency-Key' => 'shared-key'];

        Sanctum::actingAs($alice, ['*']);
        $this->initiate($aliceOrder, [], $headers)->assertStatus(201);

        Sanctum::actingAs($bob, ['*']);
        $this->initiate($bobOrder, [], $headers)->assertStatus(201)->assertHeaderMissing('Idempotent-Replayed');
    }

    public function test_vendor_does_not_see_online_orders_until_paid(): void
    {
        $vendorUser = User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);
        $vendorUser->roles()->attach(Role::firstOrCreate(['slug' => 'vendor'], ['name' => 'Vendor'])->id);
        $vendor = Vendor::create([
            'user_id' => $vendorUser->id,
            'business_name' => 'Gate Kitchen',
            'owner_name' => 'Gate Owner',
            'phone' => '9898900011',
            'vendor_type' => 'restaurant',
            'status' => 'approved',
            'is_active' => true,
        ]);

        $customer = $this->customer();
        $online = $this->order($customer, ['vendor_id' => $vendor->id]);
        $cash = $this->order($customer, ['vendor_id' => $vendor->id, 'payment_method' => 'cash_on_delivery']);
        $walletPaid = $this->order($customer, ['vendor_id' => $vendor->id, 'payment_method' => 'wallet', 'payment_status' => 'paid']);
        $walletShort = $this->order($customer, ['vendor_id' => $vendor->id, 'payment_method' => 'wallet', 'payment_status' => 'partial_paid']);

        Sanctum::actingAs($vendorUser, ['*']);
        $numbers = collect($this->getJson('/api/v1/vendor/orders')->assertOk()->json('data'))->pluck('order_number');
        $this->assertTrue($numbers->contains($cash->order_number));
        $this->assertTrue($numbers->contains($walletPaid->order_number));
        $this->assertFalse($numbers->contains($walletShort->order_number));
        $this->assertFalse($numbers->contains($online->order_number));
        $this->getJson("/api/v1/vendor/orders/{$online->id}")->assertNotFound();

        Sanctum::actingAs($customer, ['*']);
        $this->pay($online)->assertOk();

        Sanctum::actingAs($vendorUser, ['*']);
        $numbers = collect($this->getJson('/api/v1/vendor/orders')->assertOk()->json('data'))->pluck('order_number');
        $this->assertTrue($numbers->contains($online->order_number));
    }

    private function customer(): User
    {
        return User::factory()->create(['user_type' => 'customer', 'is_active' => true]);
    }

    private function order(User $customer, array $overrides = []): Order
    {
        return Order::create(array_merge([
            'order_number' => 'ORD_'.Str::upper(Str::random(10)),
            'user_id' => $customer->id,
            'order_type' => 'food',
            'status' => 'PENDING',
            'payment_status' => 'pending',
            'payment_method' => 'online',
            'subtotal' => 200,
            'delivery_fee' => 30,
            'total_amount' => 230,
        ], $overrides));
    }

    private function initiate(Order $order, array $overrides = [], array $headers = []): TestResponse
    {
        return $this->postJson('/api/v1/payments/initiate', array_merge([
            'payable_type' => 'order',
            'payable_id' => $order->id,
            'payment_method' => 'upi',
        ], $overrides), $headers);
    }

    private function verify(string $paymentNumber, string $providerOrderId): TestResponse
    {
        return $this->postJson('/api/v1/payments/verify', [
            'payment_number' => $paymentNumber,
            'provider_order_id' => $providerOrderId,
            'provider_payment_id' => MockPaymentProvider::paymentIdForOrder($providerOrderId),
            'signature' => 'mock-signature',
        ]);
    }

    private function pay(Order $order): TestResponse
    {
        $init = $this->initiate($order)->assertStatus(201);

        return $this->verify($init->json('data.payment_number'), $init->json('data.provider_order_id'));
    }

    private function webhook(string $providerOrderId, string $providerPaymentId, int $amountPaise, int $createdAt = 1): TestResponse
    {
        return $this->call('POST', '/api/v1/webhooks/razorpay', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_RAZORPAY_SIGNATURE' => 'sig_test',
        ], json_encode([
            'event' => 'payment.captured',
            'created_at' => $createdAt,
            'payload' => [
                'payment' => ['entity' => [
                    'id' => $providerPaymentId,
                    'order_id' => $providerOrderId,
                    'amount' => $amountPaise,
                    'currency' => 'INR',
                    'status' => 'captured',
                ]],
            ],
        ]));
    }
}
