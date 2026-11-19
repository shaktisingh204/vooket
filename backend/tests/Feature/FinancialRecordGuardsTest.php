<?php

namespace Tests\Feature;

use App\Exceptions\ImmutableRecordException;
use App\Models\AppSetting;
use App\Models\FinancialStatusLog;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentTransaction;
use App\Models\Payout;
use App\Models\Refund;
use App\Models\Settlement;
use App\Models\SettlementItem;
use App\Models\User;
use App\Models\Vendor;
use App\Services\CommissionService;
use App\Services\RefundService;
use App\Services\WithdrawalService;
use App\Support\Money;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Payments, refunds, payouts and settlements: recorded amounts are written
 * once, status moves only through validated transitions that are logged, and
 * corrections are booked as new entries.
 */
class FinancialRecordGuardsTest extends TestCase
{
    use RefreshDatabase;

    public function test_recorded_amounts_on_payments_refunds_and_payouts_cannot_change(): void
    {
        $payment = $this->payment(['amount_paise' => null]);
        $refund = $this->refund($payment);
        $payout = $this->payout();

        // A NULL amount may be filled in once...
        $payment->update(['amount_paise' => 24000]);
        $this->assertSame(24000, $payment->fresh()->amount_paise);

        // ...but a recorded amount never changes.
        $this->assertThrows(fn () => $payment->fresh()->update(['amount_paise' => 1]), ImmutableRecordException::class);
        $this->assertThrows(fn () => $payment->fresh()->update(['amount' => 1]), ImmutableRecordException::class);
        $this->assertThrows(fn () => $payment->fresh()->update(['currency' => 'USD']), ImmutableRecordException::class);
        $this->assertThrows(fn () => $refund->update(['amount' => 1]), ImmutableRecordException::class);
        $this->assertThrows(fn () => $payout->update(['amount' => 1]), ImmutableRecordException::class);

        $this->assertSame('240.00', (string) $payment->fresh()->amount);
        $this->assertSame('100.00', (string) $refund->fresh()->amount);
        $this->assertSame('500.00', (string) $payout->fresh()->amount);

        // Non-monetary bookkeeping on the same rows is still allowed.
        $payout->fresh()->update(['admin_remark' => 'Checked']);
        $this->assertSame('Checked', $payout->fresh()->admin_remark);
    }

    public function test_finance_records_cannot_be_deleted_or_bulk_rewritten(): void
    {
        $payment = $this->payment();
        $refund = $this->refund($payment);
        $payout = $this->payout();
        $settlement = $this->settlement();

        foreach ([$payment, $refund, $payout, $settlement] as $record) {
            $this->assertThrows(fn () => $record->delete(), ImmutableRecordException::class);
        }

        $this->assertThrows(fn () => Payment::whereKey($payment->id)->update(['status' => 'FAILED']), ImmutableRecordException::class);
        $this->assertThrows(fn () => Refund::query()->update(['amount' => 1]), ImmutableRecordException::class);
        $this->assertThrows(fn () => Payout::whereKey($payout->id)->increment('amount', 10), ImmutableRecordException::class);
        $this->assertThrows(fn () => Settlement::query()->decrement('net_payable', 10), ImmutableRecordException::class);
        $this->assertThrows(fn () => Payment::query()->delete(), ImmutableRecordException::class);

        // A bulk write that leaves amount and status alone is not blocked.
        $this->assertSame(1, Payout::whereKey($payout->id)->update(['admin_remark' => 'Bulk note']));

        $this->assertSame(1, Payment::count());
        $this->assertSame('SUCCESS', $payment->fresh()->status);
        $this->assertSame('500.00', (string) $payout->fresh()->amount);
    }

    public function test_settlement_items_and_payment_transactions_are_append_only(): void
    {
        $settlement = $this->settlement();
        $item = $settlement->settlementItems()->firstOrFail();
        $transaction = PaymentTransaction::create([
            'payment_id' => $this->payment()->id,
            'status' => 'SUCCESS',
            'event_name' => 'payment.captured',
            'payload' => ['amount' => 24000],
        ]);

        $this->assertThrows(fn () => $item->update(['amount' => 1]), ImmutableRecordException::class);
        $this->assertThrows(fn () => $item->delete(), ImmutableRecordException::class);
        $this->assertThrows(fn () => SettlementItem::query()->update(['amount' => 1]), ImmutableRecordException::class);
        $this->assertThrows(fn () => $transaction->update(['status' => 'FAILED']), ImmutableRecordException::class);
        $this->assertThrows(fn () => $transaction->delete(), ImmutableRecordException::class);

        $this->assertSame('100.00', (string) $item->fresh()->amount);
        $this->assertSame('SUCCESS', $transaction->fresh()->status);
    }

    public function test_status_changes_outside_transition_status_are_refused(): void
    {
        $payment = $this->payment(['status' => 'INITIATED']);
        $refund = $this->refund($payment, ['status' => 'REQUESTED']);
        $payout = $this->payout();
        $settlement = $this->settlement();

        $this->assertThrows(fn () => $payment->update(['status' => 'SUCCESS']), ImmutableRecordException::class);
        $this->assertThrows(fn () => $refund->update(['status' => 'COMPLETED']), ImmutableRecordException::class);
        $this->assertThrows(fn () => $payout->update(['status' => 'SUCCESS']), ImmutableRecordException::class);
        $this->assertThrows(fn () => $settlement->update(['status' => 'paid']), ImmutableRecordException::class);

        $this->assertSame('INITIATED', $payment->fresh()->status);
        $this->assertSame('REQUESTED', $refund->fresh()->status);
        $this->assertSame('PENDING', $payout->fresh()->status);
        $this->assertSame('processing', $settlement->fresh()->status);
    }

    public function test_transitions_follow_each_lifecycle_and_are_logged_with_reason_and_actor(): void
    {
        $admin = User::factory()->create(['user_type' => 'admin']);
        $payout = $this->payout();

        $payout->transitionStatus('PROCESSING', reason: 'Sent to bank', actorId: $admin->id);
        $payout->transitionStatus('SUCCESS', ['utr' => 'HDFCN5202611200001'], 'Marked paid', $admin->id, ['utr' => 'HDFCN5202611200001']);

        // SUCCESS is final: no way back to PENDING or on to FAILED.
        $this->assertThrows(fn () => $payout->transitionStatus('PENDING'), ImmutableRecordException::class);
        $this->assertThrows(fn () => $payout->transitionStatus('FAILED'), ImmutableRecordException::class);
        $this->assertSame('SUCCESS', $payout->fresh()->status);
        $this->assertSame('HDFCN5202611200001', $payout->fresh()->utr);

        $logs = $payout->financialStatusLogs()->get();
        $this->assertSame([[null, 'PENDING'], ['PENDING', 'PROCESSING'], ['PROCESSING', 'SUCCESS']], $logs->map(fn ($log) => [$log->from_status, $log->to_status])->all());
        $this->assertSame('Marked paid', $logs[2]->reason);
        $this->assertSame($admin->id, $logs[2]->actor_id);
        $this->assertSame(['utr' => 'HDFCN5202611200001'], $logs[2]->context);

        // A rejected refund cannot be revived; a payment cannot jump from
        // INITIATED straight to REFUNDED.
        $payment = $this->payment(['status' => 'INITIATED']);
        $refund = $this->refund($payment, ['status' => 'REQUESTED']);
        $refund->transitionStatus('REJECTED', reason: 'Duplicate request');
        $this->assertThrows(fn () => $refund->transitionStatus('APPROVED'), ImmutableRecordException::class);
        $this->assertThrows(fn () => $payment->transitionStatus('REFUNDED'), ImmutableRecordException::class);

        // The log itself is append-only.
        $log = FinancialStatusLog::firstOrFail();
        $this->assertThrows(fn () => $log->update(['to_status' => 'FAILED']), ImmutableRecordException::class);
        $this->assertThrows(fn () => $log->delete(), ImmutableRecordException::class);
    }

    public function test_service_status_changes_are_recorded_in_the_status_log(): void
    {
        $admin = User::factory()->create(['user_type' => 'admin']);
        $payment = $this->payment();
        $refund = $this->refund($payment, ['status' => 'REQUESTED']);
        $payout = $this->payout();

        app(RefundService::class)->approve($refund, $admin);
        app(WithdrawalService::class)->markPayoutFailed($payout, 'Account closed', $admin);

        $refundLog = $refund->financialStatusLogs()->get()->last();
        $this->assertSame(['REQUESTED', 'APPROVED', $admin->id], [$refundLog->from_status, $refundLog->to_status, $refundLog->actor_id]);

        $payoutLog = $payout->financialStatusLogs()->get()->last();
        $this->assertSame(['PENDING', 'FAILED', 'Account closed', $admin->id], [$payoutLog->from_status, $payoutLog->to_status, $payoutLog->reason, $payoutLog->actor_id]);
    }

    public function test_settlement_totals_move_only_by_recalculation_from_items(): void
    {
        $settlement = $this->settlement();

        $this->assertThrows(fn () => $settlement->update(['net_payable' => 999]), ImmutableRecordException::class);
        $this->assertThrows(fn () => $settlement->update(['amount_paid' => 100]), ImmutableRecordException::class);

        // A correction is a new item; the totals follow from the items.
        $settlement->settlementItems()->create([
            'source_type' => 'refund',
            'source_id' => 1,
            'amount' => 30,
            'direction' => 'debit',
            'description' => 'Refund reversal',
            'meta' => ['order_id' => 1],
        ]);
        $settlement->recalculateTotals();

        $settlement->refresh();
        $this->assertSame('70.00', (string) $settlement->net_payable);
        $this->assertSame('30.00', (string) $settlement->total_refunds);
        $this->assertSame('110.00', (string) $settlement->gross_earnings);
        $this->assertSame('10.00', (string) $settlement->total_commission);
    }

    public function test_refinalizing_an_order_books_an_adjustment_line_instead_of_editing_the_settlement_item(): void
    {
        $this->setFoodCommission(10);
        $order = $this->deliveredOrder(subtotal: 1000);
        app(CommissionService::class)->finalizeForOrder($order);

        $settlement = Settlement::where('vendor_id', $order->vendor_id)->sole();
        $original = $settlement->settlementItems()->sole();
        $this->assertSame('900.00', (string) $original->amount);

        // The commission rule changes and the order is finalized again.
        $this->setFoodCommission(20);
        app(CommissionService::class)->finalizeForOrder($order->fresh());
        app(CommissionService::class)->finalizeForOrder($order->fresh());

        $items = $settlement->settlementItems()->orderBy('id')->get();
        $this->assertCount(2, $items, 'One adjustment line, and none for the unchanged replay');
        $this->assertSame('900.00', (string) $items[0]->fresh()->amount);
        $this->assertSame(Settlement::ITEM_ORDER_ADJUSTMENT, $items[1]->source_type);
        $this->assertSame('debit', $items[1]->direction);
        $this->assertSame('100.00', (string) $items[1]->amount);
        $this->assertSame('100.00', $items[1]->meta['commission_delta']);
        $this->assertSame('-100.00', $items[1]->meta['net_delta']);

        $settlement->refresh();
        $this->assertSame('800.00', (string) $settlement->net_payable);
        $this->assertSame('200.00', (string) $settlement->total_commission);
        $this->assertSame('1000.00', (string) $settlement->gross_earnings);
        $this->assertSame('0.00', (string) $settlement->total_refunds);
        $this->assertSame(1, Settlement::count());
    }

    public function test_paying_a_settlement_records_the_transition_and_derives_amount_paid(): void
    {
        $this->setFoodCommission(10);
        $order = $this->deliveredOrder(subtotal: 1000);
        app(CommissionService::class)->finalizeForOrder($order);
        $vendor = Vendor::findOrFail($order->vendor_id);
        $vendor->update(['bank_account_name' => 'Ledger Kitchen', 'bank_account_number' => '123456789012', 'bank_ifsc' => 'HDFC0001234']);
        AppSetting::where('key', 'vendor_min_wallet_balance')->update(['value' => '0']);
        config(['vendor_payout.min_wallet_balance' => '0']);

        $admin = User::factory()->create(['user_type' => 'admin']);
        $payout = app(WithdrawalService::class)->requestVendorPayout($vendor->user, Money::fromMajor(900));
        app(WithdrawalService::class)->markPayoutSuccess($payout, null, $admin, 'HDFCN5202611200002');

        $settlement = Settlement::where('vendor_id', $vendor->id)->sole();
        $this->assertSame('paid', $settlement->status);
        $this->assertSame('900.00', (string) $settlement->amount_paid);

        $log = $settlement->financialStatusLogs()->get()->last();
        $this->assertSame(['processing', 'paid'], [$log->from_status, $log->to_status]);
        $this->assertSame($payout->id, $log->context['payout_id']);
    }

    /**
     * Raw SQL bypasses the model guards; on MySQL the triggers refuse it.
     */
    public function test_database_triggers_refuse_raw_edits_of_recorded_amounts_and_deletes(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Write-once triggers are installed on MySQL/MariaDB only.');
        }

        $payment = $this->payment(['amount_paise' => null]);
        $refund = $this->refund($payment);
        $payout = $this->payout();
        $settlement = $this->settlement();
        $item = $settlement->settlementItems()->firstOrFail();

        $this->assertThrows(fn () => DB::table('payments')->where('id', $payment->id)->update(['amount' => 1]), QueryException::class);
        $this->assertThrows(fn () => DB::table('refunds')->where('id', $refund->id)->update(['amount' => 1]), QueryException::class);
        $this->assertThrows(fn () => DB::table('payouts')->where('id', $payout->id)->update(['amount' => 1]), QueryException::class);
        $this->assertThrows(fn () => DB::table('settlements')->where('id', $settlement->id)->update(['total_adjustments' => 5]), QueryException::class);
        $this->assertThrows(fn () => DB::table('settlement_items')->where('id', $item->id)->update(['amount' => 1]), QueryException::class);
        $this->assertThrows(fn () => DB::table('financial_status_logs')->update(['to_status' => 'X']), QueryException::class);

        foreach (['payments', 'refunds', 'payouts', 'settlements', 'settlement_items', 'financial_status_logs'] as $table) {
            $this->assertThrows(fn () => DB::table($table)->delete(), QueryException::class);
        }

        // amount_paise may be filled once, then it is frozen too.
        DB::table('payments')->where('id', $payment->id)->update(['amount_paise' => 24000]);
        $this->assertThrows(fn () => DB::table('payments')->where('id', $payment->id)->update(['amount_paise' => 1]), QueryException::class);

        $this->assertSame('240.00', (string) DB::table('payments')->where('id', $payment->id)->value('amount'));
        $this->assertSame(24000, (int) DB::table('payments')->where('id', $payment->id)->value('amount_paise'));
    }

    private function setFoodCommission(float $rate): void
    {
        AppSetting::updateOrCreate(
            ['group' => 'commission', 'key' => 'food_commission'],
            ['value' => (string) $rate, 'label' => 'Food commission', 'type' => 'number']
        );
    }

    private function deliveredOrder(float $subtotal): Order
    {
        $vendor = Vendor::create([
            'user_id' => User::factory()->create(['user_type' => 'vendor', 'is_active' => true])->id,
            'business_name' => 'Guard Kitchen',
            'owner_name' => 'Owner',
            'phone' => '98'.random_int(10000000, 99999999),
            'vendor_type' => 'restaurant',
            'status' => 'approved',
            'is_active' => true,
            'commission_rate' => null,
        ]);

        return Order::create([
            'order_number' => 'ORD_'.Str::upper(Str::random(8)),
            'user_id' => User::factory()->create(['user_type' => 'customer'])->id,
            'vendor_id' => $vendor->id,
            'order_type' => 'food',
            'status' => 'DELIVERED',
            'payment_status' => 'paid',
            'payment_method' => 'online',
            'subtotal' => $subtotal,
            'total_amount' => $subtotal,
            'delivered_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function payment(array $overrides = []): Payment
    {
        $suffix = Str::upper(Str::random(8));

        return Payment::create(array_merge([
            'payment_number' => 'PAY_'.$suffix,
            'user_id' => User::factory()->create(['user_type' => 'customer'])->id,
            'amount' => 240,
            'amount_paise' => 24000,
            'currency' => 'INR',
            'method' => 'card',
            'gateway' => 'razorpay',
            'status' => 'SUCCESS',
            'idempotency_key' => 'PG_'.$suffix,
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function refund(Payment $payment, array $overrides = []): Refund
    {
        return Refund::create(array_merge([
            'refund_number' => 'RFD_'.Str::upper(Str::random(8)),
            'payment_id' => $payment->id,
            'user_id' => $payment->user_id,
            'amount' => 100,
            'currency' => 'INR',
            'status' => 'COMPLETED',
        ], $overrides));
    }

    private function payout(): Payout
    {
        return Payout::create([
            'payout_number' => 'PO_'.Str::upper(Str::random(8)),
            'party_type' => 'driver',
            'amount' => 500,
            'currency' => 'INR',
            'status' => 'PENDING',
            'mode' => 'bank_transfer',
        ]);
    }

    private function settlement(): Settlement
    {
        $settlement = Settlement::create([
            'settlement_number' => 'STL_'.Str::upper(Str::random(10)),
            'party_type' => 'vendor',
            'gross_earnings' => 110,
            'total_commission' => 10,
            'net_payable' => 100,
            'status' => 'processing',
            'period_type' => 'daily',
            'period_start' => now()->toDateString(),
            'period_end' => now()->toDateString(),
        ]);

        $settlement->settlementItems()->create([
            'source_type' => 'order',
            'source_id' => 1,
            'amount' => 100,
            'direction' => 'credit',
            'description' => 'Net payout for a test order',
            'meta' => ['gross' => 110, 'commission' => 10, 'net' => 100],
        ]);

        return $settlement;
    }
}
