<?php

namespace App\Support\Admins;

use App\Models\User;

/**
 * The platform admins who receive operational alerts (SOS incidents and other
 * admin notifications): active, not banned, holding the super_admin role.
 * Shared by NotificationDispatcher::notifyAdmins (push) and
 * SosIncidentService (inbox) so both reach the same people.
 */
class PlatformAdmins
{
    /**
     * @return list<int>
     */
    public static function activeIds(): array
    {
        return User::query()
            ->where('is_active', true)
            ->whereNull('banned_at')
            ->whereHas('roles', fn ($query) => $query->where('slug', 'super_admin'))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }
}
