<?php

namespace Tests\Feature;

use App\Infrastructure\Interfaces\PaymentGatewayInterface;
use App\Infrastructure\Providers\Payments\RazorpayProvider;
use App\Models\User;
use App\Services\SavedCardService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SavedCardsTest extends TestCase
{
    use RefreshDatabase;

    private function useRazorpay(): void
    {
        config(['payments.saved_cards.enabled' => true]);

        $this->app->instance(PaymentGatewayInterface::class, new RazorpayProvider([
            'service' => 'payments',
            'credentials' => ['key_id' => 'rzp_test_key', 'key_secret' => 'secret'],
        ]));

        Http::fake([
            'api.razorpay.com/v1/customers' => Http::response(['id' => 'cust_ABC123']),
            'api.razorpay.com/v1/customers/cust_ABC123/tokens' => Http::response(['items' => [
                ['id' => 'token_card1', 'method' => 'card', 'created_at' => 1700000000, 'card' => [
                    'last4' => '1111', 'network' => 'Visa', 'issuer' => 'HDFC', 'type' => 'credit', 'expiry_month' => 12, 'expiry_year' => 2030,
                ]],
                ['id' => 'token_upi1', 'method' => 'upi'],
            ]]),
            'api.razorpay.com/v1/customers/cust_ABC123/tokens/*' => Http::response(['deleted' => true]),
        ]);
    }

    public function test_saved_cards_are_hidden_while_the_feature_is_off(): void
    {
        config(['payments.saved_cards.enabled' => false]);
        Sanctum::actingAs(User::factory()->create(['user_type' => 'customer']));

        $this->getJson('/api/v1/payments/saved-cards')
            ->assertOk()
            ->assertJsonPath('data.enabled', false)
            ->assertJsonPath('data.cards', []);
    }

    public function test_cards_are_listed_from_the_customers_gateway_tokens(): void
    {
        $this->useRazorpay();
        $user = User::factory()->create(['user_type' => 'customer']);
        $user->forceFill(['payment_customer_id' => 'cust_ABC123'])->save();
        Sanctum::actingAs($user);

        $cards = $this->getJson('/api/v1/payments/saved-cards')
            ->assertOk()
            ->assertJsonPath('data.enabled', true)
            ->json('data.cards');

        $this->assertCount(1, $cards);
        $this->assertEquals(['id' => 'token_card1', 'last4' => '1111', 'network' => 'Visa'], array_intersect_key($cards[0], array_flip(['id', 'last4', 'network'])));
    }

    public function test_a_customer_can_remove_their_own_card(): void
    {
        $this->useRazorpay();
        $user = User::factory()->create(['user_type' => 'customer']);
        $user->forceFill(['payment_customer_id' => 'cust_ABC123'])->save();
        Sanctum::actingAs($user);

        $this->deleteJson('/api/v1/payments/saved-cards/token_card1')->assertOk();

        Http::assertSent(fn (Request $request) => $request->method() === 'DELETE'
            && $request->url() === 'https://api.razorpay.com/v1/customers/cust_ABC123/tokens/token_card1');
    }

    public function test_a_token_that_is_not_the_customers_is_refused_without_calling_delete(): void
    {
        $this->useRazorpay();
        $user = User::factory()->create(['user_type' => 'customer']);
        $user->forceFill(['payment_customer_id' => 'cust_ABC123'])->save();
        Sanctum::actingAs($user);

        $this->deleteJson('/api/v1/payments/saved-cards/token_someoneelse')->assertNotFound();

        Http::assertNotSent(fn (Request $request) => $request->method() === 'DELETE');
    }

    public function test_the_gateway_customer_is_created_once_and_never_exposed(): void
    {
        $this->useRazorpay();
        $user = User::factory()->create(['user_type' => 'customer']);

        $first = app(SavedCardService::class)->customerIdForCheckout($user);
        $second = app(SavedCardService::class)->customerIdForCheckout($user->fresh());

        $this->assertSame('cust_ABC123', $first);
        $this->assertSame('cust_ABC123', $second);
        Http::assertSentCount(1);
        $this->assertArrayNotHasKey('payment_customer_id', $user->fresh()->toArray());
    }
}
