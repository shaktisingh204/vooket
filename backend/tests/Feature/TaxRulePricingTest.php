<?php

namespace Tests\Feature;

use App\Models\TaxRule;
use App\Services\FareCalculationService;
use App\Services\TaxRuleResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TaxRulePricingTest extends TestCase
{
    use RefreshDatabase;

    public function test_ride_fare_without_its_own_tax_rate_uses_the_active_ride_tax_rule(): void
    {
        $rule = ['base_fare' => 100, 'per_km' => 0, 'per_minute' => 0, 'tax_rate' => 0, 'minimum_fare' => 0];
        $fares = app(FareCalculationService::class);

        $this->assertSame(0.0, $fares->calculate($rule, 5, 10)['tax_amount']);

        TaxRule::create(['name' => 'GST all', 'service' => 'all', 'rate' => 18]);
        TaxRule::create(['name' => 'GST rides', 'service' => 'ride', 'rate' => 5]);
        TaxRule::create(['name' => 'Old GST rides', 'service' => 'ride', 'rate' => 12, 'is_active' => false]);

        $quote = $fares->calculate($rule, 5, 10);
        $this->assertSame(5.0, $quote['tax_amount']);
        $this->assertSame(105.0, $quote['estimated_fare']);

        // A fare rule's own tax rate still wins.
        $this->assertSame(12.0, $fares->calculate(array_merge($rule, ['tax_rate' => 12]), 5, 10)['tax_amount']);
    }

    public function test_service_specific_rule_beats_the_all_services_rule(): void
    {
        TaxRule::create(['name' => 'GST all', 'service' => 'all', 'rate' => 18]);
        TaxRule::create(['name' => 'GST food', 'service' => 'food', 'rate' => 5]);
        TaxRule::create(['name' => 'Flat cess', 'service' => 'grocery', 'type' => 'fixed', 'rate' => 2]);
        $resolver = app(TaxRuleResolver::class);

        $this->assertSame(5.0, $resolver->percentFor('food'));
        $this->assertSame(18.0, $resolver->percentFor('grocery'));
        $this->assertNull($resolver->percentFor('food', 'US'));
    }
}
