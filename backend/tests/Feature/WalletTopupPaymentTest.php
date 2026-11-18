<?php

namespace Tests\Feature;

use App\Infrastructure\Providers\Payments\MockPaymentProvider;
use App\Models\Payment;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WalletTopupPaymentTest extends TestCase
{
    use RefreshDatabase;

    private function makeCustomer(string $phone = '9110000001'): User
    {
        return User::create(['name' => 'Customer', 'phone' => $phone, 'user_type' => 'customer', 'is_active' => true]);
    }

    public function test_topup_initiates_a_payment_intent(): void
    {
        $customer = $this->makeCustomer();

        Sanctum::actingAs($customer, ['*']);

        $response = $this->postJson('/api/v1/wallet/topup', [
            'amount' => 250.0,
            'payment_method' => 'upi',
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.payment_number', Payment::first()->payment_number)
            ->assertJsonPath('data.provider_order_id', Payment::first()->provider_order_id)
            ->assertJsonPath('data.amount_paise', 25000)
            ->assertJsonPath('data.mock', true);

        $this->assertDatabaseHas('payments', [
            'status' => 'INITIATED',
            'payable_type' => Wallet::class,
            'amount_paise' => 25000,
        ]);
    }

    public function test_verify_topup_credits_the_wallet_exactly_once(): void
    {
        $customer = $this->makeCustomer();

        Sanctum::actingAs($customer, ['*']);

        $initiate = $this->postJson('/api/v1/wallet/topup', [
            'amount' => 250.0,
            'payment_method' => 'upi',
        ])->assertStatus(201);

        $payload = $initiate->json('data');

        $verify = $this->postJson('/api/v1/wallet/verify-payment', [
            'payment_number' => $payload['payment_number'],
            'provider_order_id' => $payload['provider_order_id'],
            'provider_payment_id' => MockPaymentProvider::paymentIdForOrder($payload['provider_order_id']),
            'signature' => 'sig_test',
        ]);

        $verify->assertOk()
            ->assertJsonPath('data.status', 'SUCCESS')
            ->assertJsonPath('data.wallet.balance', '250.00');

        $this->assertDatabaseHas('payments', ['payment_number' => $payload['payment_number'], 'status' => 'SUCCESS']);
        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $customer->id,
            'type' => 'TOP_UP',
            'direction' => 'credit',
            'status' => 'completed',
        ]);

        $second = $this->postJson('/api/v1/wallet/verify-payment', [
            'payment_number' => $payload['payment_number'],
            'provider_order_id' => $payload['provider_order_id'],
            'provider_payment_id' => MockPaymentProvider::paymentIdForOrder($payload['provider_order_id']),
            'signature' => 'sig_test',
        ]);

        $second->assertOk()->assertJsonPath('data.already_processed', true);
        $this->assertSame('250.00', (string) Wallet::where('user_id', $customer->id)->value('balance'));
        $this->assertSame(1, WalletTransaction::where('user_id', $customer->id)->where('type', 'TOP_UP')->count());
    }

    public function test_topup_outside_allowed_range_is_rejected(): void
    {
        $customer = $this->makeCustomer();

        Sanctum::actingAs($customer, ['*']);

        $this->postJson('/api/v1/wallet/topup', [
            'amount' => 2.0,
            'payment_method' => 'upi',
        ])->assertStatus(422);
    }

    public function test_contract_topup_with_amount_only_returns_razorpay_fields_and_verify_credits_once(): void
    {
        $customer = $this->makeCustomer();

        Sanctum::actingAs($customer, ['*']);

        $data = $this->postJson('/api/v1/wallet/topup', ['amount' => 300])
            ->assertStatus(201)
            ->assertJsonPath('data.amount', 300)
            ->assertJsonPath('data.currency', 'INR')
            ->json('data');

        $this->assertNotEmpty($data['topup_id']);
        $this->assertNotEmpty($data['razorpay_order_id']);
        $this->assertNotEmpty($data['key_id']);

        $verifyPayload = [
            'topup_id' => $data['topup_id'],
            'razorpay_order_id' => $data['razorpay_order_id'],
            'razorpay_payment_id' => MockPaymentProvider::paymentIdForOrder($data['razorpay_order_id']),
            'razorpay_signature' => 'sig_test',
        ];

        $this->postJson('/api/v1/wallet/topup/verify', $verifyPayload)
            ->assertOk()
            ->assertJsonPath('data.balance', '300.00');

        $this->postJson('/api/v1/wallet/topup/verify', $verifyPayload)
            ->assertOk()
            ->assertJsonPath('data.already_processed', true)
            ->assertJsonPath('data.balance', '300.00');

        $this->assertSame(1, WalletTransaction::where('user_id', $customer->id)->where('type', 'TOP_UP')->count());
    }

    public function test_webhook_credits_topup_and_later_verify_does_not_double_credit(): void
    {
        $customer = $this->makeCustomer();

        Sanctum::actingAs($customer, ['*']);

        $data = $this->postJson('/api/v1/wallet/topup', ['amount' => 120])->assertStatus(201)->json('data');
        $paymentId = MockPaymentProvider::paymentIdForOrder($data['razorpay_order_id']);

        $this->call('POST', '/api/v1/webhooks/razorpay', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_RAZORPAY_SIGNATURE' => 'sig_test',
        ], json_encode([
            'event' => 'payment.captured',
            'created_at' => 1,
            'payload' => ['payment' => ['entity' => [
                'id' => $paymentId,
                'order_id' => $data['razorpay_order_id'],
                'amount' => 12000,
                'currency' => 'INR',
                'status' => 'captured',
            ]]],
        ]))->assertOk();

        $this->assertSame('120.00', (string) Wallet::where('user_id', $customer->id)->value('balance'));

        $this->postJson('/api/v1/wallet/topup/verify', [
            'topup_id' => $data['topup_id'],
            'razorpay_order_id' => $data['razorpay_order_id'],
            'razorpay_payment_id' => $paymentId,
            'razorpay_signature' => 'sig_test',
        ])->assertOk()->assertJsonPath('data.balance', '120.00');

        $this->assertSame(1, WalletTransaction::where('user_id', $customer->id)->where('type', 'TOP_UP')->count());
    }

    public function test_user_cannot_verify_another_users_topup(): void
    {
        $owner = $this->makeCustomer();
        $attacker = $this->makeCustomer('9110000002');

        Sanctum::actingAs($owner, ['*']);
        $data = $this->postJson('/api/v1/wallet/topup', ['amount' => 100])->assertStatus(201)->json('data');

        Sanctum::actingAs($attacker, ['*']);
        $this->postJson('/api/v1/wallet/topup/verify', [
            'topup_id' => $data['topup_id'],
            'razorpay_order_id' => $data['razorpay_order_id'],
            'razorpay_payment_id' => MockPaymentProvider::paymentIdForOrder($data['razorpay_order_id']),
            'razorpay_signature' => 'sig_test',
        ])->assertNotFound();

        $this->assertSame(0, WalletTransaction::where('type', 'TOP_UP')->count());
    }

    public function test_topup_verify_requires_signature_fields(): void
    {
        Sanctum::actingAs($this->makeCustomer(), ['*']);

        $data = $this->postJson('/api/v1/wallet/topup', ['amount' => 100])->assertStatus(201)->json('data');

        $this->postJson('/api/v1/wallet/topup/verify', ['topup_id' => $data['topup_id']])->assertStatus(422);
        $this->assertSame(0, WalletTransaction::where('type', 'TOP_UP')->count());
    }
}
