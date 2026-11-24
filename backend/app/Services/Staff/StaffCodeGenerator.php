<?php

namespace App\Services\Staff;

use App\Models\StaffProfile;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;

/**
 * Staff IDs in the form VKT-STF-0001.
 *
 * A new staff account gets the next free number. Staff that existed before
 * staff IDs were mandatory are given one the first time they are listed, so
 * every staff member shown in the admin panel carries a Staff ID. A super
 * admin may change an ID to any unique value afterwards.
 */
class StaffCodeGenerator
{
    public const PREFIX = 'VKT-STF-';

    public const PAD = 4;

    /**
     * The next unused Staff ID after the highest VKT-STF-#### in use.
     */
    public function next(): string
    {
        $highest = StaffProfile::query()
            ->where('employee_code', 'like', self::PREFIX.'%')
            ->pluck('employee_code')
            ->map(fn (string $code) => substr($code, strlen(self::PREFIX)))
            ->filter(fn (string $suffix) => ctype_digit($suffix))
            ->map(fn (string $suffix) => (int) $suffix)
            ->max() ?? 0;

        return self::PREFIX.str_pad((string) ($highest + 1), self::PAD, '0', STR_PAD_LEFT);
    }

    /**
     * Give the staff profile a Staff ID when it has none. Retries once when a
     * concurrent request took the same number (unique index).
     */
    public function ensureFor(StaffProfile $profile): StaffProfile
    {
        if ($profile->employee_code !== null && $profile->employee_code !== '') {
            return $profile;
        }

        for ($attempt = 0; $attempt < 3; $attempt++) {
            try {
                $profile->employee_code = $this->next();
                $profile->save();

                return $profile;
            } catch (QueryException $e) {
                $profile->employee_code = null;

                if ($attempt === 2) {
                    throw $e;
                }
            }
        }

        return $profile;
    }

    /**
     * Ensure every listed staff member has a profile with a Staff ID.
     *
     * @param  Collection<int, User>  $users
     * @return Collection<int, StaffProfile> keyed by user id
     */
    public function ensureForUsers(Collection $users): Collection
    {
        $profiles = StaffProfile::query()
            ->with('department')
            ->whereIn('user_id', $users->pluck('id'))
            ->get()
            ->keyBy('user_id');

        foreach ($users as $user) {
            $profile = $profiles->get($user->id)
                ?? StaffProfile::query()->firstOrCreate(['user_id' => $user->id]);

            $profiles->put($user->id, $this->ensureFor($profile));
        }

        return $profiles;
    }
}
