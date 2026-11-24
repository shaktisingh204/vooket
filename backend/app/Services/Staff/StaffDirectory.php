<?php

namespace App\Services\Staff;

use App\Http\Middleware\EnsureAdminAccess;
use App\Models\Role;
use App\Models\StaffProfile;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who counts as staff: every user holding at least one admin-panel role
 * (EnsureAdminAccess::isAdminRole: super_admin, the admin system roles and
 * custom roles). Customers, vendors and partners never do.
 */
class StaffDirectory
{
    /**
     * @return list<int>
     */
    public function adminRoleIds(): array
    {
        return Role::query()
            ->get(['id', 'slug', 'is_system'])
            ->filter(fn (Role $role) => EnsureAdminAccess::isAdminRole($role->slug, (bool) $role->is_system))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    /**
     * @return Builder<User>
     */
    public function query(): Builder
    {
        $roleIds = $this->adminRoleIds();

        return User::query()->whereHas('roles', fn (Builder $q) => $q->whereIn('roles.id', $roleIds === [] ? [0] : $roleIds));
    }

    public function isStaff(User $user): bool
    {
        return $this->query()->whereKey($user->id)->exists();
    }

    /**
     * Staff that may be given new work: active and not banned.
     */
    public function isAssignable(int $userId): bool
    {
        return $this->query()
            ->whereKey($userId)
            ->where('is_active', true)
            ->whereNull('banned_at')
            ->exists();
    }

    /**
     * Whether the user holds a permission through an admin role (super
     * admins hold all). A vendor or partner role never counts.
     */
    public function can(User $user, string $permission): bool
    {
        if ($user->hasRole(EnsureAdminAccess::SUPER_ADMIN_ROLE)) {
            return true;
        }

        return $user->roles()
            ->with('permissions:permissions.id,permissions.slug')
            ->get()
            ->filter(fn (Role $role) => EnsureAdminAccess::isAdminRole($role->slug, (bool) $role->is_system))
            ->flatMap(fn (Role $role) => $role->permissions->pluck('slug'))
            ->contains($permission);
    }

    public function profileFor(User $user): StaffProfile
    {
        return StaffProfile::query()->firstOrCreate(['user_id' => $user->id]);
    }

    /**
     * Who-did-it identity for audit trails: name, Staff ID, mobile number,
     * email and designation of each actor, keyed by user id. Users without
     * a staff profile (e.g. a customer acting on their own account) get a
     * null Staff ID.
     *
     * @param  iterable<int|null>  $userIds
     * @return array<int, array{id: int, name: string|null, staff_code: string|null, phone: string|null, email: string|null, designation: string|null}>
     */
    public function actorIdentities(iterable $userIds): array
    {
        $ids = collect($userIds)->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();

        if ($ids === []) {
            return [];
        }

        $profiles = StaffProfile::query()->whereIn('user_id', $ids)->get(['user_id', 'employee_code', 'designation'])->keyBy('user_id');

        return User::withTrashed()
            ->whereIn('id', $ids)
            ->get(['id', 'name', 'email', 'phone'])
            ->mapWithKeys(fn (User $user) => [$user->id => [
                'id' => $user->id,
                'name' => $user->name,
                'staff_code' => $profiles->get($user->id)?->employee_code,
                'phone' => $user->phone,
                'email' => $user->email,
                'designation' => $profiles->get($user->id)?->designation,
            ]])
            ->all();
    }

    public static function timezone(): string
    {
        return (string) config('staff.timezone', 'Asia/Kolkata');
    }

    /**
     * UTC bounds of a working day (staff timezone).
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public static function dayBounds(string $date): array
    {
        $start = CarbonImmutable::parse($date, self::timezone())->startOfDay();

        return [$start->utc(), $start->endOfDay()->utc()];
    }

    /**
     * UTC bounds of an inclusive range of working days.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public static function rangeBounds(string $from, string $to): array
    {
        return [
            CarbonImmutable::parse($from, self::timezone())->startOfDay()->utc(),
            CarbonImmutable::parse($to, self::timezone())->endOfDay()->utc(),
        ];
    }

    public static function localDate(\DateTimeInterface $moment): string
    {
        return CarbonImmutable::instance($moment)->setTimezone(self::timezone())->toDateString();
    }

    public static function today(): string
    {
        return CarbonImmutable::now(self::timezone())->toDateString();
    }
}
