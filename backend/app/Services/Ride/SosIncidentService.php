<?php

namespace App\Services\Ride;

use App\Models\Notification;
use App\Models\Ride;
use App\Models\RideStatusHistory;
use App\Models\SosIncident;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Records customer SOS alerts as incidents the admin/support team must act
 * on. This does NOT contact emergency services; callers must say so honestly
 * and direct the rider to the national emergency number.
 */
class SosIncidentService
{
    /** Ride statuses during which a customer may raise an SOS. */
    public const ACTIVE_RIDE_STATUSES = ['DRIVER_ARRIVED', 'IN_PROGRESS'];

    /**
     * Raise (or return the already-open) SOS incident for a ride.
     *
     * @param  array{latitude?: float|null, longitude?: float|null, message?: string|null}  $details
     * @return array{incident: SosIncident, created: bool}
     */
    public function raise(Ride $ride, User $user, array $details = []): array
    {
        return DB::transaction(function () use ($ride, $user, $details) {
            // Lock the parent ride row first. A FOR UPDATE on a non-existent
            // incident row locks nothing (READ COMMITTED) or takes gap locks
            // that deadlock on INSERT (REPEATABLE READ); the ride row always
            // exists, so concurrent SOS presses for one ride serialize here.
            $ride = Ride::query()->whereKey($ride->id)->lockForUpdate()->firstOrFail();

            $existing = SosIncident::query()
                ->where('ride_id', $ride->id)
                ->whereIn('status', [SosIncident::STATUS_OPEN, SosIncident::STATUS_ACKNOWLEDGED])
                ->first();

            if ($existing) {
                return ['incident' => $existing, 'created' => false];
            }

            $incident = SosIncident::create([
                'ride_id' => $ride->id,
                'user_id' => $user->id,
                'driver_id' => $ride->driver_id,
                'ride_status' => $ride->status,
                'status' => SosIncident::STATUS_OPEN,
                'latitude' => $details['latitude'] ?? null,
                'longitude' => $details['longitude'] ?? null,
                'message' => $details['message'] ?? null,
            ]);

            RideStatusHistory::create([
                'ride_id' => $ride->id,
                'status' => 'SOS',
                'notes' => 'SOS triggered by customer (incident #'.$incident->id.')',
                'changed_by' => $user->id,
            ]);

            $this->alertAdmins($incident, $ride);

            Log::critical('ride.sos_raised', [
                'sos_incident_id' => $incident->id,
                'ride_id' => $ride->id,
                'user_id' => $user->id,
                'driver_id' => $ride->driver_id,
            ]);

            return ['incident' => $incident, 'created' => true];
        });
    }

    /**
     * In-app alert for every active super admin so the incident shows up in
     * the admin inbox in addition to the SOS incident queue.
     */
    private function alertAdmins(SosIncident $incident, Ride $ride): void
    {
        $adminIds = User::query()
            ->where('is_active', true)
            ->whereHas('roles', fn ($q) => $q->where('slug', 'super_admin'))
            ->pluck('id');

        foreach ($adminIds as $adminId) {
            Notification::create([
                'user_id' => $adminId,
                'title' => 'SOS raised on ride '.$ride->ride_number,
                'body' => 'A customer pressed SOS during an active ride. Review and contact them immediately.',
                'type' => 'support',
                'channel' => 'in_app',
                'reference_type' => SosIncident::class,
                'reference_id' => $incident->id,
                'data' => [
                    'sos_incident_id' => $incident->id,
                    'ride_id' => $ride->id,
                ],
                'sent_at' => now(),
            ]);
        }
    }

    /**
     * Admin workflow: acknowledge or resolve an incident.
     */
    public function updateStatus(SosIncident $incident, User $admin, string $status, ?string $adminNotes = null): SosIncident
    {
        $attributes = ['status' => $status];

        if ($adminNotes !== null) {
            $attributes['admin_notes'] = $adminNotes;
        }

        if (in_array($status, [SosIncident::STATUS_ACKNOWLEDGED, SosIncident::STATUS_RESOLVED], true) && ! $incident->acknowledged_at) {
            $attributes['acknowledged_at'] = now();
            $attributes['acknowledged_by'] = $admin->id;
        }

        if ($status === SosIncident::STATUS_RESOLVED) {
            $attributes['resolved_at'] = now();
            $attributes['resolved_by'] = $admin->id;
        }

        $incident->update($attributes);

        return $incident->refresh();
    }
}
