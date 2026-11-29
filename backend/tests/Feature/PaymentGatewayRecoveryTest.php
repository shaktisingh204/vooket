<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\Order;
use App\Services\PaymentGatewayRecoveryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * PG recovery (R4-2a): a configurable % of the gross vendor payout is
 * withheld so the vendor carries the Razorpay / UPI fee we paid for them.
 * The deduction respects the `applies_to` scope — online only by default.
 */
class PaymentGatewayRecoveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_zero_percent_returns_null(): void
    {
        $this->setRecovery('0', 'online_only');

        $order = new Order(['payment_method' => 'online']);

        $this->assertNull(app(PaymentGatewayRecoveryService::class)->compute($order, 400.0));
    }

    public function test_online_order_computes_percent_of_gross(): void
    {
        $this->setRecovery('3', 'online_only');

        $order = new Order(['payment_method' => 'online']);
        $result = app(PaymentGatewayRecoveryService::class)->compute($order, 400.0);

        $this->assertNotNull($result);
        $this->assertEqualsWithDelta(12.0, $result['amount'], 0.01);
        $this->assertSame(3.0, $result['percent']);
        $this->assertSame('online_only', $result['applies_to']);
    }

    public function test_cod_order_is_skipped_when_scope_is_online_only(): void
    {
        $this->setRecovery('3', 'online_only');

        $order = new Order(['payment_method' => 'cash_on_delivery']);

        $this->assertNull(app(PaymentGatewayRecoveryService::class)->compute($order, 400.0));
    }

    public function test_cod_order_is_charged_when_scope_is_all(): void
    {
        $this->setRecovery('3', 'all');

        $order = new Order(['payment_method' => 'cash_on_delivery']);
        $result = app(PaymentGatewayRecoveryService::class)->compute($order, 400.0);

        $this->assertNotNull($result);
        $this->assertEqualsWithDelta(12.0, $result['amount'], 0.01);
    }

    public function test_wallet_paid_order_is_never_charged(): void
    {
        $this->setRecovery('3', 'all');

        $order = new Order(['payment_method' => 'wallet']);

        $this->assertNull(app(PaymentGatewayRecoveryService::class)->compute($order, 400.0));
    }

    public function test_zero_gross_returns_null(): void
    {
        $this->setRecovery('3', 'all');

        $order = new Order(['payment_method' => 'online']);

        $this->assertNull(app(PaymentGatewayRecoveryService::class)->compute($order, 0.0));
    }

    private function setRecovery(string $percent, string $appliesTo): void
    {
        AppSetting::updateOrCreate(
            ['key' => PaymentGatewayRecoveryService::SETTING_PERCENT],
            ['group' => 'payouts', 'label' => 'Payment gateway recovery %', 'value' => $percent, 'type' => 'number', 'sort_order' => 10]
        );
        AppSetting::updateOrCreate(
            ['key' => PaymentGatewayRecoveryService::SETTING_APPLIES_TO],
            ['group' => 'payouts', 'label' => 'PG recovery applies to', 'value' => $appliesTo, 'type' => 'select', 'sort_order' => 11]
        );
    }
}
