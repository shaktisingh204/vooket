<?php

namespace Tests\Feature;

use App\Models\DeliveryPartner;
use App\Models\IncentiveAwardEvent;
use App\Models\IncentiveRule;
use App\Models\Order;
use App\Models\PartnerShiftBooking;
use App\Models\Role;
use App\Models\User;
use App\Services\IncentiveService;
use App\Services\WalletService;
use Database\Seeders\ConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * R4-9c: when a delivery partner's completion count crosses an active
 * {@see IncentiveRule}'s threshold, one bonus is awarded (amount =
 * bonus_amount * weather_multiplier * festival_multiplier) and the wallet
 * is credited. Duplicate completions within the same daily bucket must
 * not double-award.
 */
class IncentiveRuleAwardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ConfigurationSeeder::class);
    }

    public function test_bonus_fires_once_threshold_is_crossed_and_is_idempotent(): void
    {
        [$user, $partner] = $this->makePartner();

        $rule = IncentiveRule::create([
            'name' => 'Peak lunch 5-orders',
            'effective_from' => now()->subDay()->toDateString(),
            'effective_until' => now()->addDay()->toDateString(),
            'zone_id' => null,
            'service' => 'food',
            'trigger' => IncentiveRule::TRIGGER_ORDERS_COMPLETED,
            'threshold' => 5,
            'bonus_amount' => 100,
            'weather_multiplier' => 1.5,
            'festival_multiplier' => 2.0,
            'is_active' => true,
        ]);

        // Simulate five completed orders for this partner today.
        for ($i = 0; $i < 5; $i++) {
            $this->placeDeliveredOrder($user, $partner->id);
        }

        /** @var IncentiveService $service */
        $service = app(IncentiveService::class);

        $awarded = $service->evaluateForCompletion($user, PartnerShiftBooking::PARTY_DELIVERY_PARTNER, 'food', null);

        $this->assertCount(1, $awarded);

        $event = IncentiveAwardEvent::query()
            ->where('rule_id', $rule->id)
            ->where('party_type', PartnerShiftBooking::PARTY_DELIVERY_PARTNER)
            ->where('subject_id', $partner->id)
            ->first();

        $this->assertNotNull($event);
        $this->assertSame(300.00, round((float) $event->amount, 2), 'amount == bonus_amount * weather_multiplier * festival_multiplier');

        // A second evaluation within the same day must not double-award.
        $this->placeDeliveredOrder($user, $partner->id);
        $again = $service->evaluateForCompletion($user, PartnerShiftBooking::PARTY_DELIVERY_PARTNER, 'food', null);
        $this->assertCount(0, $again);

        $this->assertSame(1, IncentiveAwardEvent::query()
            ->where('rule_id', $rule->id)
            ->where('subject_id', $partner->id)
            ->count());

        // Wallet was credited exactly once.
        $balance = app(WalletService::class)->getBalance($user, 'delivery_partner');
        $this->assertSame(300.00, round((float) $balance, 2));
    }

    public function test_threshold_not_yet_crossed_does_not_award(): void
    {
        [$user, $partner] = $this->makePartner();

        IncentiveRule::create([
            'name' => 'Peak lunch 5-orders',
            'effective_from' => now()->subDay()->toDateString(),
            'service' => 'food',
            'trigger' => IncentiveRule::TRIGGER_ORDERS_COMPLETED,
            'threshold' => 5,
            'bonus_amount' => 100,
            'weather_multiplier' => 1.0,
            'festival_multiplier' => 1.0,
            'is_active' => true,
        ]);

        for ($i = 0; $i < 4; $i++) {
            $this->placeDeliveredOrder($user, $partner->id);
        }

        $awarded = app(IncentiveService::class)
            ->evaluateForCompletion($user, PartnerShiftBooking::PARTY_DELIVERY_PARTNER, 'food', null);

        $this->assertCount(0, $awarded);
        $this->assertSame(0, IncentiveAwardEvent::query()->count());
    }

    /**
     * @return array{0: User, 1: DeliveryPartner}
     */
    private function makePartner(): array
    {
        $user = User::factory()->create(['user_type' => 'delivery_partner']);
        $role = Role::firstOrCreate(['slug' => 'delivery_partner'], ['name' => 'Delivery Partner']);
        $user->roles()->attach($role);

        $partner = DeliveryPartner::create([
            'user_id' => $user->id,
            'status' => 'approved',
            'service_type' => 'food',
            'service_types' => ['food'],
            'vehicle_type' => 'bike',
            'vehicle_number' => 'KA01AB'.$user->id,
        ]);

        return [$user, $partner];
    }

    private function placeDeliveredOrder(User $customer, int $partnerId): Order
    {
        return Order::create([
            'order_number' => 'TEST-'.uniqid(),
            'user_id' => $customer->id,
            'order_type' => 'food',
            'status' => 'DELIVERED',
            'payment_status' => 'paid',
            'delivery_partner_id' => $partnerId,
            'subtotal' => 100,
            'total' => 150,
        ]);
    }
}
