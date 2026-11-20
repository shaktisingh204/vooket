<?php

namespace App\Services;

use App\Exceptions\PaymentMethodNotAllowedException;
use App\Models\CustomerAccountEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Per-customer payment permissions (`users.cod_enabled`,
 * `users.online_enabled`).
 *
 * The flags only ever change through this service so that every change is
 * written to the customer account history with who made it (admin / staff
 * name, or "System"), the reason, and the date-time, plus the audit log.
 *
 * - COD covers cash on delivery orders and cash rides.
 * - Online covers gateway payments (`online`). The in-app wallet is the
 *   customer's own prepaid balance and stays available either way.
 */
class CustomerPaymentPermissionService
{
    public const FLAGS = ['cod_enabled', 'online_enabled'];

    /** @var list<string> */
    public const COD_METHODS = ['cash_on_delivery', 'cod', 'cash'];

    /** @var list<string> */
    public const ONLINE_METHODS = ['online'];

    public function __construct(
        private CustomerAccountHistoryService $history,
        private AuditService $audit,
    ) {}

    /**
     * Change permissions as an admin. A reason is mandatory.
     *
     * @param  array{cod_enabled?: bool, online_enabled?: bool}  $changes
     * @return array{changed: bool, user: User, event: CustomerAccountEvent|null}
     */
    public function changeByAdmin(User $customer, array $changes, User $admin, string $reason): array
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('A reason is required to change payment permissions.');
        }

        return $this->apply($customer, $changes, $admin, $reason, []);
    }

    /**
     * Change permissions automatically (actor "System"), e.g. the
     * cancellation rule turning COD off. Idempotent: no history row is
     * written when the flags already hold the requested values.
     *
     * @param  array{cod_enabled?: bool, online_enabled?: bool}  $changes
     * @param  array<string, mixed>  $meta
     * @return array{changed: bool, user: User, event: CustomerAccountEvent|null}
     */
    public function changeBySystem(User $customer, array $changes, string $reason, array $meta = []): array
    {
        return $this->apply($customer, $changes, null, $reason, $meta);
    }

    /**
     * Convenience for automatic COD rules.
     *
     * @param  array<string, mixed>  $meta
     */
    public function disableCodBySystem(User $customer, string $reason, array $meta = []): bool
    {
        return $this->changeBySystem($customer, ['cod_enabled' => false], $reason, $meta)['changed'];
    }

    /**
     * Refuse a checkout / booking whose payment method is disabled for the
     * customer. Unknown methods (e.g. wallet) are always allowed here.
     *
     * @throws PaymentMethodNotAllowedException
     */
    public function assertAllowed(User $customer, ?string $paymentMethod): void
    {
        $method = strtolower(trim((string) $paymentMethod));

        if (in_array($method, self::COD_METHODS, true) && ! $customer->codEnabled()) {
            // Turned off by the automatic cancellation rule: say so
            // ("Cash on delivery is disabled after 2 cancellations — pay online").
            $rule = app(CodCancellationRuleService::class);

            throw new PaymentMethodNotAllowedException(
                $rule->disabledByRule($customer)
                    ? (string) $rule->statusFor($customer)['cod_message']
                    : 'Cash on delivery is not available on your account. Please pay online or with your wallet.',
                'cod_disabled'
            );
        }

        if (in_array($method, self::ONLINE_METHODS, true) && ! $customer->onlinePaymentEnabled()) {
            throw new PaymentMethodNotAllowedException(
                'Online payment is not available on your account. Please choose another payment method.',
                'online_payment_disabled'
            );
        }
    }

    /**
     * @return array{cod_enabled: bool, online_enabled: bool}
     */
    public function permissionsOf(User $customer): array
    {
        return [
            'cod_enabled' => $customer->codEnabled(),
            'online_enabled' => $customer->onlinePaymentEnabled(),
        ];
    }

    /**
     * @param  array{cod_enabled?: bool, online_enabled?: bool}  $changes
     * @param  array<string, mixed>  $meta
     * @return array{changed: bool, user: User, event: CustomerAccountEvent|null}
     */
    private function apply(User $customer, array $changes, ?User $actor, string $reason, array $meta): array
    {
        $changes = array_map(fn ($value) => (bool) $value, array_intersect_key($changes, array_flip(self::FLAGS)));

        if ($changes === []) {
            throw new InvalidArgumentException('Nothing to change.');
        }

        return DB::transaction(function () use ($customer, $changes, $actor, $reason, $meta) {
            /** @var User $locked */
            $locked = User::query()->whereKey($customer->id)->lockForUpdate()->firstOrFail();
            $current = $this->permissionsOf($locked);

            $old = [];
            $new = [];
            foreach ($changes as $flag => $value) {
                if ($current[$flag] !== $value) {
                    $old[$flag] = $current[$flag];
                    $new[$flag] = $value;
                }
            }

            if ($new === []) {
                return ['changed' => false, 'user' => $locked, 'event' => null];
            }

            $locked->forceFill($new)->save();

            $event = $this->history->record(
                $locked,
                CustomerAccountEvent::EVENT_PAYMENT_PERMISSION_CHANGED,
                $actor,
                $reason,
                $old,
                $new,
                $meta,
            );

            $this->audit->log(
                'customer_payment_permissions_changed',
                User::class,
                $locked->id,
                $old,
                $new,
                $reason,
                'warning',
                $meta + ['source' => $actor ? 'admin' : 'system'],
                $actor,
            );

            return ['changed' => true, 'user' => $locked, 'event' => $event];
        });
    }
}
