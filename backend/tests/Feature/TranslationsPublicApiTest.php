<?php

namespace Tests\Feature;

use App\Models\Translation;
use App\Models\User;
use App\Services\LocalizationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * R4-10: coverage for the public translation payload and the user's
 * preferred-locale endpoint consumed by the four frontend apps, plus the
 * English fallback contract of {@see LocalizationService::resolve()}.
 */
class TranslationsPublicApiTest extends TestCase
{
    use RefreshDatabase;

    private function signedInCustomer(): User
    {
        $user = User::factory()->create(['user_type' => 'customer', 'is_active' => true]);
        Sanctum::actingAs($user, ['*']);

        return $user;
    }

    public function test_index_returns_namespaced_key_body_map_for_locale(): void
    {
        Translation::create(['namespace' => 'notification', 'key' => 'order.placed', 'locale' => 'hi', 'title' => null, 'body' => 'ऑर्डर मिला']);
        Translation::create(['namespace' => 'notification', 'key' => 'order.cancelled', 'locale' => 'hi', 'title' => null, 'body' => 'ऑर्डर रद्द']);
        Translation::create(['namespace' => 'ui', 'key' => 'cta.pay', 'locale' => 'hi', 'title' => null, 'body' => 'भुगतान करें']);
        // English row that must not leak into the Hindi payload.
        Translation::create(['namespace' => 'ui', 'key' => 'cta.pay', 'locale' => 'en', 'title' => null, 'body' => 'Pay now']);

        $this->signedInCustomer();

        $response = $this->getJson('/api/v1/translations?locale=hi');

        $response->assertOk();
        $data = $response->json('data');
        $this->assertSame('ऑर्डर मिला', $data['notification']['order.placed']);
        $this->assertSame('ऑर्डर रद्द', $data['notification']['order.cancelled']);
        $this->assertSame('भुगतान करें', $data['ui']['cta.pay']);
    }

    public function test_index_rejects_unsupported_locale_with_422(): void
    {
        $this->signedInCustomer();

        $response = $this->getJson('/api/v1/translations?locale=xx');

        $response->assertStatus(422);
    }

    public function test_profile_locale_update_persists_preferred_locale(): void
    {
        $user = $this->signedInCustomer();

        $response = $this->patchJson('/api/v1/profile/locale', ['locale' => 'hi']);

        $response->assertStatus(204);
        $this->assertSame('hi', $user->fresh()->preferred_locale);
    }

    public function test_resolve_falls_back_to_english_when_hi_row_missing(): void
    {
        Translation::create(['namespace' => 'notification', 'key' => 'order.placed', 'locale' => 'en', 'title' => 'Order placed', 'body' => 'Order #{num} placed.']);

        $user = User::factory()->create(['preferred_locale' => 'hi']);

        $resolved = app(LocalizationService::class)->resolve('notification', 'order.placed', $user, ['num' => 'XYZ']);

        $this->assertSame('Order placed', $resolved['title']);
        $this->assertSame('Order #XYZ placed.', $resolved['body']);
    }

    public function test_upsert_through_the_admin_api_busts_the_public_cache(): void
    {
        Translation::create(['namespace' => 'ui', 'key' => 'cta.pay', 'locale' => 'hi', 'title' => null, 'body' => 'भुगतान करें']);

        // Warm the cache.
        $first = LocalizationService::publicPayload('hi');
        $this->assertSame('भुगतान करें', $first['ui']['cta.pay']);

        // Simulate an admin upsert bumping updated_at (which is what the admin
        // TranslationController::upsert does through updateOrCreate).
        $row = Translation::where('locale', 'hi')->where('key', 'cta.pay')->firstOrFail();
        $this->travel(2)->seconds();
        $row->body = 'अभी भुगतान करें';
        $row->save();

        $second = LocalizationService::publicPayload('hi');
        $this->assertSame('अभी भुगतान करें', $second['ui']['cta.pay']);
    }
}
