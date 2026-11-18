<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Driver KYC documents used to hang only off a vehicles row, but nothing ever
 * created one, so every driver document upload failed. Documents now always
 * belong to the driver (driver_id) and are linked to the driver's vehicle
 * when one exists. Vehicle detail columns the driver profile does not
 * collect become nullable, and a vehicle is backfilled for every driver that
 * already has a vehicle number.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vehicles', function (Blueprint $table) {
            $table->unsignedBigInteger('vehicle_type_id')->nullable()->change();
            $table->string('make')->nullable()->change();
            $table->string('model')->nullable()->change();
            $table->string('color')->nullable()->change();
        });

        Schema::table('vehicle_documents', function (Blueprint $table) {
            $table->unsignedBigInteger('vehicle_id')->nullable()->change();
            $table->foreignId('driver_id')->nullable()->after('id')->constrained()->cascadeOnDelete();
        });

        // Keyset (id-cursor) iteration: both filters stop matching rows as
        // they are processed, which would make offset chunking skip rows.
        DB::table('vehicle_documents')
            ->whereNull('driver_id')
            ->lazyById(500, 'id')
            ->each(function (object $document): void {
                $driverId = DB::table('vehicles')->where('id', $document->vehicle_id)->value('driver_id');

                if ($driverId !== null) {
                    DB::table('vehicle_documents')->where('id', $document->id)->update(['driver_id' => $driverId]);
                }
            });

        DB::table('drivers')
            ->whereNull('deleted_at')
            ->whereNotNull('vehicle_number')
            ->where('vehicle_number', '!=', '')
            ->whereNotExists(fn ($query) => $query->select(DB::raw(1))->from('vehicles')->whereColumn('vehicles.driver_id', 'drivers.id'))
            ->lazyById(500, 'drivers.id', 'id')
            ->each(function (object $driver): void {
                $registration = strtoupper((string) preg_replace('/[\s-]+/', '', (string) $driver->vehicle_number));

                if ($registration === '' || DB::table('vehicles')->where('registration_number', $registration)->exists()) {
                    return;
                }

                DB::table('vehicles')->insert([
                    'driver_id' => $driver->id,
                    'vehicle_type_id' => $driver->vehicle_type_id,
                    'model' => $driver->vehicle_model,
                    'color' => $driver->vehicle_color,
                    'registration_number' => $registration,
                    'status' => $driver->status === 'approved' ? 'approved' : 'pending',
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            });
    }

    public function down(): void
    {
        Schema::table('vehicle_documents', function (Blueprint $table) {
            $table->dropConstrainedForeignId('driver_id');
        });
    }
};
