<?php

namespace App\Services;

use App\Http\Middleware\EnsureAdminAccess;
use App\Models\CustomerAccountEvent;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/**
 * Writes and reads the customer account history (admin "History" tab).
 *
 * Every admin change to a customer account (payment permissions, ban /
 * activate, profile edits, wallet adjustments, level overrides, password
 * actions) and every automatic change made by the platform (e.g. COD turned
 * off by the cancellation rule) is recorded here with who, why and when.
 */
class CustomerAccountHistoryService
{
    public const SYSTEM_ACTOR_NAME = 'System';

    /**
     * Record a change made by an admin / staff member. A null actor records
     * the change as made by the system.
     *
     * @param  array<string, mixed>  $oldValues
     * @param  array<string, mixed>  $newValues
     * @param  array<string, mixed>  $meta
     */
    public function record(
        User $customer,
        string $event,
        ?User $actor,
        ?string $reason = null,
        array $oldValues = [],
        array $newValues = [],
        array $meta = [],
    ): CustomerAccountEvent {
        if ($actor === null) {
            return $this->recordSystem($customer, $event, $reason ?? '', $oldValues, $newValues, $meta);
        }

        return CustomerAccountEvent::create([
            'user_id' => $customer->id,
            'event' => $event,
            'actor_type' => CustomerAccountEvent::ACTOR_ADMIN,
            'actor_id' => $actor->id,
            'actor_name' => $actor->name ?: ('User #'.$actor->id),
            'actor_role' => $this->roleOf($actor),
            'reason' => $this->clip($reason),
            'old_values' => $oldValues ?: null,
            'new_values' => $newValues ?: null,
            'meta' => $meta ?: null,
        ]);
    }

    /**
     * Record an automatic change made by the platform (actor "System").
     *
     * @param  array<string, mixed>  $oldValues
     * @param  array<string, mixed>  $newValues
     * @param  array<string, mixed>  $meta
     */
    public function recordSystem(
        User $customer,
        string $event,
        string $reason,
        array $oldValues = [],
        array $newValues = [],
        array $meta = [],
    ): CustomerAccountEvent {
        return CustomerAccountEvent::create([
            'user_id' => $customer->id,
            'event' => $event,
            'actor_type' => CustomerAccountEvent::ACTOR_SYSTEM,
            'actor_id' => null,
            'actor_name' => self::SYSTEM_ACTOR_NAME,
            'actor_role' => null,
            'reason' => $this->clip($reason),
            'old_values' => $oldValues ?: null,
            'new_values' => $newValues ?: null,
            'meta' => $meta ?: null,
        ]);
    }

    /**
     * Newest first.
     *
     * @return LengthAwarePaginator<int, CustomerAccountEvent>
     */
    public function history(User $customer, int $perPage = 20, ?string $event = null): LengthAwarePaginator
    {
        return CustomerAccountEvent::query()
            ->where('user_id', $customer->id)
            ->when($event, fn ($query) => $query->where('event', $event))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(max(1, min($perPage, 100)));
    }

    private function roleOf(User $actor): ?string
    {
        $slugs = $actor->roles()->pluck('slug')->all();

        if (in_array(EnsureAdminAccess::SUPER_ADMIN_ROLE, $slugs, true)) {
            return EnsureAdminAccess::SUPER_ADMIN_ROLE;
        }

        foreach ($slugs as $slug) {
            if (! in_array($slug, EnsureAdminAccess::NON_ADMIN_ROLES, true)) {
                return $slug;
            }
        }

        return $slugs[0] ?? null;
    }

    private function clip(?string $reason): ?string
    {
        $reason = $reason === null ? null : trim($reason);

        return $reason === null || $reason === '' ? null : mb_substr($reason, 0, 500);
    }
}
