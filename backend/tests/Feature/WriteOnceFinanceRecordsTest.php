<?php

namespace Tests\Feature;

use App\Exceptions\ImmutableRecordException;
use App\Models\AppSetting;
use App\Models\AuditLog;
use App\Models\Commission;
use App\Models\CommissionReversal;
use App\Models\DeliveryPartner;
use App\Models\DeliveryPartnerEarning;
use App\Models\FinancialAdjustment;
use App\Models\Order;
use App\Models\Refund;
use App\Models\Role;
use App\Models\User;
use App\Models\Vendor;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\CommissionReversalService;
use App\Services\CommissionService;
use App\Services\RefundService;
use App\Services\WalletService;
use App\Support\Money;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * Financial records are written once; corrections are new entries.
 */
class WriteOnceFinanceRecordsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_wallet_movement_cannot_be_edited_deleted_or_bulk_rewritten(): void
    {
        $user = User::factory()->create(['user_type' => 'customer']);
        $transaction = app(WalletService::class)->credit($user, 'customer', 100, 'CREDIT', null, null, 'Top up');

        $this->assertThrows(fn () => $transaction->update(['amount' => 1000]), ImmutableRecordException::class);
        $this->assertThrows(fn () => $transaction->update(['status' => 'reversed']), ImmutableRecordException::class);
        $this->assertThrows(fn () => $transaction->delete(), ImmutableRecordException::class);
        $this->assertThrows(fn () => WalletTransaction::query()->update(['amount' => 1]), ImmutableRecordException::class);
        $this->assertThrows(fn () => WalletTransaction::whereKey($transaction->id)->delete(), ImmutableRecordException::class);
        $this->assertThrows(fn () => WalletTransaction::whereKey($transaction->id)->increment('amount'), ImmutableRecordException::class);

        $stored = WalletTransaction::findOrFail($transaction->id);
        $this->assertSame('100.00', (string) $stored->amount);
        $this->assertSame('completed', $stored->status);
    }

    public function test_a_wallet_correction_is_a_new_adjustment_and_the_original_rows_stay_untouched(): void
    {
        $user = User::factory()->create(['user_type' => 'customer']);
        $admin = User::factory()->create(['user_type' => 'super_admin']);
        $wallet = app(WalletService::class);
        $original = $wallet->credit($user, 'customer', 100, 'CREDIT', null, null, 'Credited by mistake');

        $wallet->adjust($user, 'customer', Money::fromMajor(100), 'debit', 'Reverse mistaken credit', $admin);

        $this->assertSame('0.00', (string) Wallet::where('user_id', $user->id)->value('balance'));
        $this->assertSame('100.00', (string) $original->fresh()->amount);
        $this->assertSame(2, WalletTransaction::where('user_id', $user->id)->count());

        $adjustment = FinancialAdjustment::firstOrFail();
        $this->assertSame($admin->id, $adjustment->adjusted_by);
        $this->assertThrows(fn () => $adjustment->update(['amount' => 5]), ImmutableRecordException::class);
        $this->assertThrows(fn () => $adjustment->delete(), ImmutableRecordException::class);
    }

    public function test_a_withdrawal_reservation_settles_once_and_is_then_final(): void
    {
        $user = User::factory()->create(['user_type' => 'vendor']);
        $wallet = app(WalletService::class);
        $wallet->credit($user, 'vendor', 500, 'CREDIT', null, null, 'Earnings');
        $reservation = $wallet->reserveForWithdrawal($user, 'vendor', Money::fromMajor(200));

        $this->assertThrows(fn () => $reservation->update(['amount' => 50]), ImmutableRecordException::class);

        $wallet->finalizeWithdrawal($reservation);

        $settled = $reservation->fresh();
        $this->assertSame('completed', $settled->status);
        $this->assertSame('200.00', (string) $settled->amount);
        $this->assertThrows(fn () => $settled->update(['status' => 'reversed']), ImmutableRecordException::class);
        $this->assertSame('300.00', (string) Wallet::where('user_id', $user->id)->value('balance'));
    }

    public function test_a_released_reservation_records_its_release_without_touching_the_amount(): void
    {
        $user = User::factory()->create(['user_type' => 'vendor']);
        $wallet = app(WalletService::class);
        $wallet->credit($user, 'vendor', 500, 'CREDIT', null, null, 'Earnings');
        $reservation = $wallet->reserveForWithdrawal($user, 'vendor', Money::fromMajor(200));

        $wallet->releaseWithdrawalReservation($reservation, 'Bank rejected');

        $released = $reservation->fresh();
        $this->assertSame('reversed', $released->status);
        $this->assertSame('Bank rejected', $released->meta['release_reason']);
        $this->assertThrows(fn () => $released->update(['status' => 'completed']), ImmutableRecordException::class);
    }

    public function test_a_refund_books_commission_reversal_entries_and_never_rewrites_the_commission(): void
    {
        [$order, $commission] = $this->deliveredOrderWithCommission(subtotal: 1000, rate: 10);
        $refund = $this->completedRefund($order, 250);

        app(RefundService::class)->reconcileDeliveredRefund($order);
        app(RefundService::class)->reconcileDeliveredRefund($order);

        $commission->refresh();
        $this->assertSame('100.00', (string) $commission->commission_amount);
        $this->assertSame('900.00', (string) $commission->net_amount);
        $this->assertSame(Commission::STATUS_PARTIALLY_REVERSED, $commission->status);
        $this->assertSame(1, CommissionReversal::count());
        $this->assertSame('25.00', (string) CommissionReversal::firstOrFail()->amount);
        $this->assertSame(75.0, $commission->netCommission());

        // The rest of the order is refunded by a second refund (a recorded
        // refund amount is never edited).
        $this->completedRefund($order, 750);
        app(CommissionReversalService::class)->reverseForOrderRefund($order, 1000, 'refund:final', cumulative: true);

        $commission->refresh();
        $this->assertSame(Commission::STATUS_REVERSED, $commission->status);
        $this->assertSame(0.0, $commission->netCommission());
        $this->assertSame('100.00', (string) $commission->commission_amount);
    }

    public function test_a_commission_cannot_be_relabelled_or_edited_outside_reversal_entries(): void
    {
        [, $commission] = $this->deliveredOrderWithCommission(subtotal: 1000, rate: 10);

        $this->assertThrows(fn () => $commission->fresh()->update(['commission_amount' => 0]), ImmutableRecordException::class);
        $this->assertThrows(fn () => $commission->fresh()->update(['status' => Commission::STATUS_REVERSED]), ImmutableRecordException::class);
        $this->assertThrows(fn () => Commission::query()->update(['status' => 'reversed']), ImmutableRecordException::class);
        $this->assertThrows(fn () => $commission->delete(), ImmutableRecordException::class);

        $reversal = app(CommissionReversalService::class)->book($commission, 'manual:1', 10000);
        $this->assertThrows(fn () => $reversal->update(['amount' => 1]), ImmutableRecordException::class);
        $this->assertThrows(fn () => $reversal->delete(), ImmutableRecordException::class);
        $this->assertNull(app(CommissionReversalService::class)->book($commission->fresh(), 'manual:1', 10000), 'A replayed key books nothing');
        $this->assertSame(Commission::STATUS_REVERSED, $commission->fresh()->status);
        $this->assertThrows(fn () => $commission->fresh()->update(['status' => 'calculated']), ImmutableRecordException::class);
    }

    public function test_dashboard_revenue_is_net_of_partial_commission_reversals(): void
    {
        [$order, $commission] = $this->deliveredOrderWithCommission(subtotal: 1000, rate: 10);
        app(CommissionReversalService::class)->reverseForOrderRefund($order, 400, 'refund:partial');

        $admin = User::factory()->create(['user_type' => 'super_admin', 'is_active' => true]);
        $admin->roles()->sync([Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin'])->id]);
        Sanctum::actingAs($admin, ['*']);

        $this->getJson('/api/v1/admin/dashboard')
            ->assertOk()
            ->assertJsonPath('data.counts.total_platform_revenue', 60);
        $this->assertSame('100.00', (string) $commission->fresh()->commission_amount);
    }

    public function test_earned_amounts_are_frozen_while_the_payout_lifecycle_can_move(): void
    {
        [$order] = $this->deliveredOrderWithCommission(subtotal: 500, rate: 10);
        $partner = DeliveryPartner::create([
            'user_id' => User::factory()->create(['user_type' => 'delivery_partner'])->id,
            'status' => 'approved',
            'service_type' => 'food',
        ]);
        $earning = DeliveryPartnerEarning::create([
            'delivery_partner_id' => $partner->id,
            'order_id' => $order->id,
            'earning_number' => 'ERN_'.Str::upper(Str::random(8)),
            'amount' => 40,
            'type' => 'delivery',
            'status' => 'earned',
        ]);

        $this->assertThrows(fn () => $earning->fresh()->update(['amount' => 400]), ImmutableRecordException::class);
        $this->assertThrows(fn () => $earning->delete(), ImmutableRecordException::class);

        $earning->update(['status' => 'paid', 'paid_at' => now()]);

        $this->assertSame('paid', $earning->fresh()->status);
        $this->assertSame('40.00', (string) $earning->fresh()->amount);
    }

    public function test_audit_entries_are_append_only(): void
    {
        $entry = AuditLog::create(['action' => 'test.action', 'entity_type' => AppSetting::class, 'level' => 'info']);

        $this->assertThrows(fn () => $entry->update(['action' => 'rewritten']), ImmutableRecordException::class);
        $this->assertThrows(fn () => $entry->delete(), ImmutableRecordException::class);
        $this->assertThrows(fn () => AuditLog::query()->delete(), ImmutableRecordException::class);
        $this->assertSame('test.action', $entry->fresh()->action);
    }

    /**
     * The MySQL triggers refuse the same edits when they bypass Eloquent.
     * Runs only against MySQL/MariaDB; SQLite has no such triggers.
     */
    public function test_database_triggers_refuse_raw_edits_of_recorded_amounts(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Write-once triggers are installed on MySQL/MariaDB only.');
        }

        $user = User::factory()->create(['user_type' => 'vendor']);
        $wallet = app(WalletService::class);
        $credit = $wallet->credit($user, 'vendor', 500, 'CREDIT', null, null, 'Earnings');
        $reservation = $wallet->reserveForWithdrawal($user, 'vendor', Money::fromMajor(200));

        $this->assertThrows(fn () => DB::table('wallet_transactions')->where('id', $credit->id)->update(['amount' => 1]), QueryException::class);
        $this->assertThrows(fn () => DB::table('wallet_transactions')->where('id', $credit->id)->update(['status' => 'reversed']), QueryException::class);
        $this->assertThrows(fn () => DB::table('wallet_transactions')->where('id', $credit->id)->delete(), QueryException::class);
        $entry = AuditLog::create(['action' => 'test.action', 'entity_type' => AppSetting::class, 'level' => 'info']);
        $this->assertThrows(fn () => DB::table('audit_logs')->where('id', $entry->id)->update(['action' => 'x']), QueryException::class);

        DB::table('wallet_transactions')->where('id', $reservation->id)->update(['status' => 'completed']);

        $this->assertSame('completed', DB::table('wallet_transactions')->where('id', $reservation->id)->value('status'));
        $this->assertSame('500.00', (string) DB::table('wallet_transactions')->where('id', $credit->id)->value('amount'));
    }

    /**
     * Raw query-builder writes bypass the model guards, so application code
     * must never update or delete these tables through DB::table(). (On MySQL
     * the database triggers refuse them as well.)
     */
    public function test_application_code_never_rewrites_financial_tables_through_raw_queries(): void
    {
        $tables = implode('|', [
            'journal_entries', 'journal_lines', 'ledger_entries', 'wallet_transactions', 'commissions',
            'commission_reversals', 'financial_adjustments', 'driver_earnings', 'delivery_partner_earnings', 'audit_logs',
            'payments', 'payment_transactions', 'refunds', 'payouts', 'settlements', 'settlement_items', 'financial_status_logs',
        ]);
        $pattern = "/DB::table\\(\\s*'({$tables})'\\s*\\)(?:(?!;).)*->(update|delete|increment|decrement|upsert|updateOrInsert)\\s*\\(/s";
        $offenders = [];

        foreach (Finder::create()->files()->in(app_path())->name('*.php') as $file) {
            if (str_ends_with($file->getRealPath(), 'FinanceResetCommand.php')) {
                continue;
            }

            if (preg_match($pattern, $file->getContents(), $match) === 1) {
                $offenders[] = $file->getRelativePathname().' ('.$match[1].')';
            }
        }

        $this->assertSame([], $offenders, 'Financial rows must be corrected with new entries, not rewritten.');
    }

    /**
     * @return array{0: Order, 1: Commission}
     */
    private function deliveredOrderWithCommission(float $subtotal, float $rate): array
    {
        AppSetting::updateOrCreate(
            ['group' => 'commission', 'key' => 'food_commission'],
            ['value' => (string) $rate, 'label' => 'Food commission', 'type' => 'number']
        );

        $vendor = Vendor::create([
            'user_id' => User::factory()->create(['user_type' => 'vendor', 'is_active' => true])->id,
            'business_name' => 'Ledger Kitchen',
            'owner_name' => 'Owner',
            'phone' => '98'.random_int(10000000, 99999999),
            'vendor_type' => 'restaurant',
            'status' => 'approved',
            'is_active' => true,
            'commission_rate' => null,
        ]);

        $order = Order::create([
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

        app(CommissionService::class)->finalizeForOrder($order);

        return [$order->fresh(), Commission::where('source_id', $order->id)->firstOrFail()];
    }

    private function completedRefund(Order $order, float $amount): Refund
    {
        return Refund::create([
            'refund_number' => 'RFD_'.Str::upper(Str::random(8)),
            'user_id' => $order->user_id,
            'refundable_type' => Order::class,
            'refundable_id' => $order->id,
            'amount' => $amount,
            'status' => 'COMPLETED',
        ]);
    }
}
