<?php

namespace App\Services;

use App\Exceptions\VehicleRegistrationConflictException;
use App\Models\Driver;
use App\Models\Vehicle;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Keeps a driver's primary Vehicle row in step with the flat vehicle fields
 * on the driver profile (vehicle_number / vehicle_model / vehicle_color /
 * vehicle_type_id), which is what registration and the profile form collect.
 */
class DriverVehicleService
{
    public static function normalizeRegistration(?string $vehicleNumber): string
    {
        return strtoupper((string) preg_replace('/[\s-]+/', '', (string) $vehicleNumber));
    }

    public function registrationTakenByAnotherDriver(Driver $driver, ?string $vehicleNumber): bool
    {
        $registration = self::normalizeRegistration($vehicleNumber);

        return $registration !== ''
            && Vehicle::where('registration_number', $registration)->where('driver_id', '!=', $driver->id)->exists();
    }

    /**
     * Create or update the driver's primary vehicle from the profile fields.
     * Returns the vehicle, or null when the driver has not given a vehicle
     * number yet. A registration already owned by another driver is never
     * stolen: by default the conflict is logged and the driver's existing
     * vehicle (if any) is returned unchanged; with $failOnConflict a
     * VehicleRegistrationConflictException is thrown instead so the caller
     * can answer 422. Losing a race on the registration unique index is
     * treated exactly like the up-front conflict check.
     *
     * @throws VehicleRegistrationConflictException
     */
    public function syncFromDriver(Driver $driver, bool $failOnConflict = false): ?Vehicle
    {
        $vehicle = $driver->vehicles()->orderBy('id')->first();
        $registration = self::normalizeRegistration($driver->vehicle_number);

        if ($registration === '') {
            return $vehicle;
        }

        if ($this->registrationTakenByAnotherDriver($driver, $registration)) {
            return $this->conflict($driver, $registration, $vehicle, $failOnConflict);
        }

        $attributes = [
            'vehicle_type_id' => $driver->vehicle_type_id,
            'model' => $driver->vehicle_model,
            'color' => $driver->vehicle_color,
            'registration_number' => $registration,
        ];

        try {
            // Savepoint: a unique-index violation must not poison an outer
            // transaction (Postgres aborts the whole transaction otherwise).
            return DB::transaction(function () use ($driver, $vehicle, $attributes, $registration) {
                if (! $vehicle) {
                    return $driver->vehicles()->create($attributes + [
                        'status' => $driver->status === 'approved' ? 'approved' : 'pending',
                        'is_active' => true,
                    ]);
                }

                if ($vehicle->registration_number !== $registration) {
                    $attributes['status'] = 'pending';
                }

                $vehicle->update($attributes);

                return $vehicle;
            });
        } catch (UniqueConstraintViolationException) {
            return $this->conflict($driver, $registration, $vehicle?->fresh(), $failOnConflict);
        }
    }

    /**
     * @throws VehicleRegistrationConflictException
     */
    private function conflict(Driver $driver, string $registration, ?Vehicle $vehicle, bool $failOnConflict): ?Vehicle
    {
        Log::warning('Driver vehicle registration already belongs to another driver', [
            'driver_id' => $driver->id,
            'registration_number' => $registration,
        ]);

        if ($failOnConflict) {
            throw new VehicleRegistrationConflictException($registration);
        }

        return $vehicle;
    }
}
