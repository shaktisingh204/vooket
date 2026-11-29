<?php

namespace Tests\Feature;

use App\Models\Country;
use App\Models\State;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorPenaltyRule;
use App\Models\VendorPenaltyRuleStateOverride;
use App\Services\VendorPenaltyService;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * R4-2b: a vendor registered in a state with an active override on a
 * penalty rule is charged the override amount rather than the rule's own.
 */
class VendorPenaltyStateOverrideTest extends TestCase
{
    use RefreshDatabase;

    public function test_rule_amount_is_used_when_no_override_matches(): void
    {
        $rule = $this->rule(80);
        $vendor = $this->vendor($this->state('KA')->id);

        $this->assertSame('80.00', (string) $rule->effectiveAmountForVendor($vendor));
        $this->assertSame('80.00', app(VendorPenaltyService::class)->computeAmount($rule, Money::zero(), $vendor)->major());
    }

    public function test_active_state_override_wins_over_rule_amount(): void
    {
        $rule = $this->rule(80);
        $delhi = $this->state('DL');

        VendorPenaltyRuleStateOverride::create([
            'rule_id' => $rule->id,
            'state_id' => $delhi->id,
            'amount' => 50,
            'is_active' => true,
        ]);

        $delhiVendor = $this->vendor($delhi->id);

        $this->assertSame('50.00', (string) $rule->effectiveAmountForVendor($delhiVendor));
        $this->assertSame('50.00', app(VendorPenaltyService::class)->computeAmount($rule, Money::zero(), $delhiVendor)->major());
    }

    public function test_disabled_override_is_ignored(): void
    {
        $rule = $this->rule(80);
        $delhi = $this->state('DL');

        VendorPenaltyRuleStateOverride::create([
            'rule_id' => $rule->id,
            'state_id' => $delhi->id,
            'amount' => 50,
            'is_active' => false,
        ]);

        $delhiVendor = $this->vendor($delhi->id);

        $this->assertSame('80.00', (string) $rule->effectiveAmountForVendor($delhiVendor));
    }

    public function test_vendor_without_state_falls_back_to_rule_amount(): void
    {
        $rule = $this->rule(80);
        $delhi = $this->state('DL');

        VendorPenaltyRuleStateOverride::create([
            'rule_id' => $rule->id,
            'state_id' => $delhi->id,
            'amount' => 50,
            'is_active' => true,
        ]);

        $vendor = $this->vendor(null);

        $this->assertSame('80.00', (string) $rule->effectiveAmountForVendor($vendor));
    }

    private function rule(float $amount): VendorPenaltyRule
    {
        return VendorPenaltyRule::updateOrCreate(
            ['reason' => VendorPenaltyRule::REASON_OUT_OF_STOCK],
            [
                'is_enabled' => true,
                'charge_type' => 'fixed',
                'amount' => $amount,
                'min_amount' => 0,
                'max_amount' => 0,
                'free_per_month' => 0,
                'applies_to' => 'all',
            ]
        );
    }

    private function state(string $code): State
    {
        $country = Country::firstOrCreate(
            ['code' => 'IN'],
            ['name' => 'India', 'phone_code' => '91', 'is_active' => true]
        );

        return State::firstOrCreate(
            ['code' => $code],
            ['name' => $code.' State', 'country_id' => $country->id]
        );
    }

    private function vendor(?int $stateId): Vendor
    {
        $user = User::factory()->create(['user_type' => 'vendor']);

        return Vendor::create([
            'user_id' => $user->id,
            'business_name' => 'Test Vendor '.uniqid(),
            'owner_name' => 'Owner',
            'phone' => '9100000000',
            'vendor_type' => 'restaurant',
            'status' => 'approved',
            'is_active' => true,
            'state_id' => $stateId,
        ]);
    }
}
