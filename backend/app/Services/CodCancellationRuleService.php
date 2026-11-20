<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\CustomerAccountEvent;
use App\Models\Order;
use App\Models\Ride;
use App\Models\User;
use App\Services\Notifications\NotificationDispatcher;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Automatic "online payment only" rule (client doc 2, requirement 2).
 *
 * When a customer has cancelled `cod_disable_after_cancellations` (admin
 * setting, default 2) of their own food / grocery orders and rides, cash on
 * delivery and cash rides are switched off for them. The change goes through
 * CustomerPaymentPermissionService, so it lands in the customer account
 * history with actor "System" and the ids of the cancellations that
 * triggered it.
 *
 * - Counted: cancellations the customer made themself (`cancelled_by` = the
 *   owner, not recorded as an admin / system action) of food and grocery
 *   orders and of rides, for any reason. Cancellations by a vendor, partner, driver, admin
 *   or the system (expiry, unpaid timeout) never count.
 * - After an admin re-enables COD, only cancellations made after that
 *   re-enable count again, so the customer gets a fresh allowance.
 * - A threshold of 0 switches the rule off.
 */
class CodCancellationRuleService
{
    public const SETTING_KEY = 'cod_disable_after_cancellations';

    public const DEFAULT_THRESHOLD = 2;

    /** `meta.rule` of the history row the rule writes. */
    public const RULE = 'customer_cancellation_limit';

    /** @var list<string> */
    public const COUNTED_ORDER_TYPES = ['food', 'grocery'];

    /**
     * Cancellations recorded as made by staff or the platform. Any other
     * cancellation of an order by its own owner is theirs, whatever account
     * type they have (a delivery partner ordering food is still the customer).
     *
     * @var list<string>
     */
    public const NOT_CUSTOMER_ACTIONS = ['admin', 'system'];

    public function __construct(
        private CustomerPaymentPermissionService $permissions,
        private NotificationDispatcher $notifications,
    ) {}

    /**
     * Number of customer cancellations that switches COD off; 0 = rule off.
     */
    public function threshold(): int
    {
        $value = AppSetting::where('key', self::SETTING_KEY)->value('value');

        if ($value === null || $value === '' || ! is_numeric($value)) {
            return self::DEFAULT_THRESHOLD;
        }

        return max(0, (int) $value);
    }

    /**
     * Customer-facing explanation, e.g. "Cash on delivery is disabled after
     * 2 cancellations — pay online".
     */
    public function message(?int $threshold = null): string
    {
        $count = max(1, $threshold ?? $this->threshold());

        return 'Cash on delivery is disabled after '.$count.' '.($count === 1 ? 'cancellation' : 'cancellations').' — pay online';
    }

    /**
     * Call after the customer cancelled one of their orders or rides. Runs
     * once the surrounding transaction commits (immediately without one), so
     * the count sees the cancellation, and a failure here never undoes the
     * cancellation itself.
     */
    public function handleCustomerCancellation(User $customer): void
    {
        $customerId = (int) $customer->id;

        DB::afterCommit(function () use ($customerId) {
            try {
                $this->evaluate($customerId);
            } catch (\Throwable $e) {
                Log::error('cod_cancellation_rule.failed', ['user_id' => $customerId, 'error' => $e->getMessage()]);
            }
        });
    }

    /**
     * Switch COD off when the customer reached the threshold. Returns true
     * when this call disabled it.
     */
    public function evaluate(int $customerId): bool
    {
        $threshold = $this->threshold();

        if ($threshold <= 0) {
            return false;
        }

        return DB::transaction(function () use ($customerId, $threshold) {
            // One evaluation per customer at a time, so two cancellations
            // committed together cannot both read a count below the limit.
            $customer = User::query()->whereKey($customerId)->lockForUpdate()->first();

            if (! $customer || ! $customer->codEnabled()) {
                return false;
            }

            $cancellations = $this->countedCancellations($customer);

            if ($cancellations['count'] < $threshold) {
                return false;
            }

            $disabled = $this->permissions->disableCodBySystem(
                $customer,
                'Cash on delivery disabled automatically after '.$cancellations['count'].' cancellations by the customer.',
                [
                    'rule' => self::RULE,
                    'threshold' => $threshold,
                    'cancellations' => $cancellations['count'],
                    'order_ids' => $cancellations['order_ids'],
                    'ride_ids' => $cancellations['ride_ids'],
                ],
            );

            if ($disabled) {
                $this->notifications->notify($customer->id, 'customer.cod_disabled', [
                    'count' => $cancellations['count'],
                ]);
            }

            return $disabled;
        });
    }

    /**
     * The customer's own cancellations since COD was last re-enabled.
     *
     * @return array{count: int, order_ids: list<int>, ride_ids: list<int>}
     */
    public function countedCancellations(User $customer): array
    {
        $since = $this->lastReenabledAt($customer);

        $orderIds = Order::query()
            ->where('user_id', $customer->id)
            ->whereIn('order_type', self::COUNTED_ORDER_TYPES)
            ->where('status', 'CANCELLED')
            ->where('cancelled_by', $customer->id)
            ->whereNotIn('cancelled_by_type', self::NOT_CUSTOMER_ACTIONS)
            ->when($since, fn ($query) => $query->where('cancelled_at', '>', $since))
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $rideIds = Ride::query()
            ->where('user_id', $customer->id)
            ->where('status', Ride::STATUS_CANCELLED)
            ->where('cancelled_by_type', 'customer')
            ->where('cancelled_by', $customer->id)
            ->when($since, fn ($query) => $query->where('cancelled_at', '>', $since))
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return [
            'count' => count($orderIds) + count($rideIds),
            'order_ids' => $orderIds,
            'ride_ids' => $rideIds,
        ];
    }

    /**
     * Whether COD is currently off because of this rule (rather than by an
     * admin decision).
     */
    public function disabledByRule(User $customer): bool
    {
        if ($customer->codEnabled()) {
            return false;
        }

        $latest = $this->codEvents($customer)->first();

        return $latest !== null
            && ($latest->new_values['cod_enabled'] ?? null) === false
            && ($latest->meta['rule'] ?? null) === self::RULE;
    }

    /**
     * The customer's payment options and, when cash is off, why.
     *
     * @return array{cod_enabled: bool, online_enabled: bool, cod_disabled_reason: string|null, cod_message: string|null, cancellation_threshold: int}
     */
    public function statusFor(User $customer): array
    {
        $threshold = $this->threshold();
        $codEnabled = $customer->codEnabled();
        $byRule = ! $codEnabled && $this->disabledByRule($customer);

        return [
            'cod_enabled' => $codEnabled,
            'online_enabled' => $customer->onlinePaymentEnabled(),
            'cod_disabled_reason' => $codEnabled ? null : ($byRule ? 'cancellation_limit' : 'admin'),
            'cod_message' => $codEnabled
                ? null
                : ($byRule
                    ? $this->message($this->ruleThresholdAtDisable($customer) ?? $threshold)
                    : 'Cash on delivery is not available on your account. Please pay online.'),
            'cancellation_threshold' => $threshold,
        ];
    }

    /**
     * The threshold in force when the rule disabled COD (the admin may have
     * changed the setting since).
     */
    private function ruleThresholdAtDisable(User $customer): ?int
    {
        $threshold = $this->codEvents($customer)->first()?->meta['threshold'] ?? null;

        return is_numeric($threshold) ? (int) $threshold : null;
    }

    private function lastReenabledAt(User $customer): ?CarbonInterface
    {
        return $this->codEvents($customer)
            ->first(fn (CustomerAccountEvent $event) => ($event->new_values['cod_enabled'] ?? null) === true)
            ?->created_at;
    }

    /**
     * Payment-permission history rows that changed COD, newest first.
     *
     * @return Collection<int, CustomerAccountEvent>
     */
    private function codEvents(User $customer): Collection
    {
        return CustomerAccountEvent::query()
            ->where('user_id', $customer->id)
            ->where('event', CustomerAccountEvent::EVENT_PAYMENT_PERMISSION_CHANGED)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->filter(fn (CustomerAccountEvent $event) => is_array($event->new_values) && array_key_exists('cod_enabled', $event->new_values))
            ->values();
    }
}
