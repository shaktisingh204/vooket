<?php

namespace Tests\Feature;

use App\Models\City;
use App\Models\Country;
use App\Models\Coupon;
use App\Models\State;
use App\Models\User;
use App\Services\CouponService;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class CouponLocationTargetingTest extends TestCase
{
    use RefreshDatabase;

    public function test_zone_restricted_coupon_is_redeemable_only_in_its_zones(): void
    {
        $coupon = $this->makeCoupon(['zone_ids' => '3,7']);
        $user = User::factory()->create(['user_type' => 'customer']);
        $service = app(CouponService::class);

        $service->validateForUser($coupon, $user, Money::fromMajor(400), ['zone_id' => 7]);

        $this->assertRejected(fn () => $service->validateForUser($coupon, $user, Money::fromMajor(400), ['zone_id' => 9]), 'This coupon is not valid in your area');
        $this->assertRejected(fn () => $service->validateForUser($coupon, $user, Money::fromMajor(400), ['zone_id' => null]), 'This coupon is not valid in your area');
        // Redemption without any location context fails closed.
        $this->assertRejected(fn () => $service->resolveForRedemption($coupon->code, Money::fromMajor(400), $user), 'This coupon is not valid in your area');
    }

    public function test_city_restricted_coupon_matches_the_delivery_city_by_name(): void
    {
        $country = Country::create(['name' => 'India', 'code' => 'IN', 'phone_code' => '+91']);
        $state = State::create(['country_id' => $country->id, 'name' => 'Rajasthan']);
        $jaipur = City::create(['state_id' => $state->id, 'name' => 'Jaipur']);
        $coupon = $this->makeCoupon(['city_ids' => (string) $jaipur->id]);
        $user = User::factory()->create(['user_type' => 'customer']);
        $service = app(CouponService::class);

        [$redeemed] = $service->resolveForRedemption($coupon->code, Money::fromMajor(400), $user, ['zone_id' => null, 'city' => ' jaipur ']);
        $this->assertSame($coupon->id, $redeemed->id);

        $this->assertRejected(fn () => $service->resolveForRedemption($coupon->code, Money::fromMajor(400), $user, ['city' => 'Delhi']), 'This coupon is not valid in your city');
        $this->assertRejected(fn () => $service->resolveForRedemption($coupon->code, Money::fromMajor(400), $user), 'This coupon is not valid in your city');
    }

    private function assertRejected(callable $attempt, string $message): void
    {
        try {
            $attempt();
            $this->fail("Expected the coupon to be rejected with: {$message}");
        } catch (RuntimeException $e) {
            $this->assertSame($message, $e->getMessage());
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeCoupon(array $attributes): Coupon
    {
        return Coupon::create(array_merge([
            'code' => strtoupper(uniqid('ZONE', false)),
            'name' => 'Local launch',
            'type' => 'fixed',
            'value' => '50',
            'min_order_amount' => '0',
            'service' => 'all',
            'is_active' => true,
            'status' => 'active',
        ], $attributes));
    }
}
