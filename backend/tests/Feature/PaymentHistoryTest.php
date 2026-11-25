<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Ride;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PaymentHistoryTest extends TestCase
{
    use RefreshDatabase;

    private function order(User $user, array $attributes = []): Order
    {
        return Order::create(array_merge([
            'order_number' => 'ORD_'.Str::upper(Str::random(8)),
            'user_id' => $user->id,
            'order_type' => 'food',
            'status' => 'DELIVERED',
            'payment_status' => 'paid',
            'payment_method' => 'online',
            'subtotal' => 200,
            'total_amount' => 230,
        ], $attributes));
    }

    private function ride(User $user, array $attributes = []): Ride
    {
        return Ride::create(array_merge([
            'ride_number' => 'RD_'.Str::upper(Str::random(8)),
            'user_id' => $user->id,
            'status' => Ride::STATUS_COMPLETED,
            'payment_method' => 'cash',
            'payment_status' => Ride::PAYMENT_STATUS_PAID,
            'pickup_latitude' => 26.9,
            'pickup_longitude' => 75.7,
            'destination_latitude' => 26.95,
            'destination_longitude' => 75.8,
            'estimated_fare' => 150,
            'final_fare' => 160,
        ], $attributes));
    }

    private function walletTransaction(User $user, string $direction, float $amount, array $attributes = []): WalletTransaction
    {
        $wallet = Wallet::firstOrCreate(['user_id' => $user->id, 'wallet_type' => 'customer'], ['balance' => 0]);

        return WalletTransaction::create(array_merge([
            'transaction_id' => 'WTX_'.Str::upper(Str::random(8)),
            'wallet_id' => $wallet->id,
            'user_id' => $user->id,
            'type' => $direction === 'credit' ? 'TOP_UP' : 'DEBIT',
            'amount' => $amount,
            'balance_before' => 0,
            'balance_after' => 0,
            'currency' => 'INR',
            'direction' => $direction,
            'status' => 'completed',
            'description' => $direction === 'credit' ? 'Wallet top-up' : 'Wallet payment',
        ], $attributes));
    }

    public function test_history_combines_orders_rides_and_wallet_newest_first(): void
    {
        $customer = User::factory()->create(['user_type' => 'customer']);
        $this->travel(-2)->days();
        $order = $this->order($customer);
        $this->travel(1)->days();
        $ride = $this->ride($customer);
        $this->travelBack();
        $this->walletTransaction($customer, 'credit', 500);
        Sanctum::actingAs($customer);

        $rows = $this->getJson('/api/v1/payments/history')->assertOk()->json('data.data');

        $this->assertSame(['wallet', 'ride', 'order'], array_column($rows, 'source'));
        $this->assertSame('ride-'.$ride->id, $rows[1]['id']);
        $this->assertEqualsWithDelta(160.0, $rows[1]['amount'], 0.001);
        $this->assertSame('credit', $rows[0]['direction']);
        $this->assertSame('Wallet top-up', $rows[0]['title']);
        $this->assertSame('Food order #'.$order->order_number, $rows[2]['title']);
    }

    public function test_nothing_charged_rows_and_duplicate_wallet_debits_are_left_out(): void
    {
        $customer = User::factory()->create(['user_type' => 'customer']);
        $paidByWallet = $this->order($customer, ['payment_method' => 'wallet']);
        $this->walletTransaction($customer, 'debit', 230, ['reference_type' => Order::class, 'reference_id' => $paidByWallet->id]);
        $this->order($customer, ['status' => 'CANCELLED', 'payment_status' => 'pending']);
        $this->ride($customer, ['status' => Ride::STATUS_NO_DRIVER_FOUND, 'payment_status' => Ride::PAYMENT_STATUS_PENDING]);
        $refunded = $this->order($customer, ['status' => 'CANCELLED', 'payment_status' => 'refunded']);
        Sanctum::actingAs($customer);

        $rows = $this->getJson('/api/v1/payments/history')->assertOk()->json('data.data');

        $this->assertEqualsCanonicalizing(['order-'.$paidByWallet->id, 'order-'.$refunded->id], array_column($rows, 'id'));

        // The wallet tab itself still lists every wallet movement.
        $walletRows = $this->getJson('/api/v1/payments/history?source=wallet')->assertOk()->json('data.data');
        $this->assertCount(1, $walletRows);
        $this->assertSame('debit', $walletRows[0]['direction']);
    }

    public function test_history_is_paginated_and_filtered_by_source(): void
    {
        $customer = User::factory()->create(['user_type' => 'customer']);

        foreach (range(1, 3) as $i) {
            $this->order($customer);
        }

        $this->ride($customer);
        Sanctum::actingAs($customer);

        $first = $this->getJson('/api/v1/payments/history?per_page=2')->assertOk();
        $first->assertJsonPath('data.total', 4)->assertJsonPath('data.last_page', 2);
        $this->assertCount(2, $first->json('data.data'));
        $this->assertCount(2, $this->getJson('/api/v1/payments/history?per_page=2&page=2')->json('data.data'));

        $orders = $this->getJson('/api/v1/payments/history?source=order')->assertOk()->json('data.data');
        $this->assertSame(['order'], array_values(array_unique(array_column($orders, 'source'))));
        $this->assertCount(3, $orders);
    }

    public function test_a_customer_never_sees_another_customers_payments(): void
    {
        $customer = User::factory()->create(['user_type' => 'customer']);
        $stranger = User::factory()->create(['user_type' => 'customer']);
        $this->order($stranger);
        $this->ride($stranger);
        $this->walletTransaction($stranger, 'credit', 100);
        Sanctum::actingAs($customer);

        $this->getJson('/api/v1/payments/history')->assertOk()->assertJsonPath('data.total', 0);
    }

    public function test_history_requires_authentication_and_valid_filters(): void
    {
        $this->getJson('/api/v1/payments/history')->assertUnauthorized();

        Sanctum::actingAs(User::factory()->create(['user_type' => 'customer']));

        $this->getJson('/api/v1/payments/history?source=vendor')->assertStatus(422);
        $this->getJson('/api/v1/payments/history?per_page=500')->assertStatus(422);
    }

    public function test_a_wallet_charge_for_an_unlisted_cancelled_ride_stays_visible(): void
    {
        $customer = User::factory()->create(['user_type' => 'customer']);
        $cancelled = $this->ride($customer, [
            'status' => Ride::STATUS_CANCELLED,
            'payment_method' => 'wallet',
            'payment_status' => Ride::PAYMENT_STATUS_PENDING,
            'final_fare' => null,
        ]);
        $fee = $this->walletTransaction($customer, 'debit', 25, [
            'reference_type' => Ride::class,
            'reference_id' => $cancelled->id,
            'description' => 'Ride cancellation fee',
        ]);
        Sanctum::actingAs($customer);

        $rows = $this->getJson('/api/v1/payments/history')->assertOk()->json('data.data');

        $this->assertSame(['wallet-'.$fee->id], array_column($rows, 'id'));
        $this->assertSame('debit', $rows[0]['direction']);
        $this->assertEqualsWithDelta(25.0, $rows[0]['amount'], 0.001);
    }
}
