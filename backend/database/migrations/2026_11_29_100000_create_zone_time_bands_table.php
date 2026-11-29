<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Time-of-day bands that shrink a zone's effective delivery radius and limit
 * the accepted payment methods for a service, so late-evening orders stay
 * within a tighter circle and (typically) move to online-only payment.
 *
 * A band applies to one `zone_id` + `service` (food/grocery/ride); the
 * optional `day_of_week` (0=Sunday .. 6=Saturday) narrows the rule to one
 * weekday, otherwise the band applies every day. When no band is in force
 * at `now()`, the zone's baseline radii and the per-customer payment
 * permissions decide; a band never widens the zone — it only narrows.
 *
 * Non-overlapping ranges per (zone, service, day_of_week) are enforced in
 * the admin service layer, not at the database, because enforcing the
 * constraint in SQL is portable neither to MySQL nor to SQLite without a
 * trigger.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('zone_time_bands', function (Blueprint $table) {
            $table->id();
            $table->foreignId('zone_id')->constrained('zones')->cascadeOnDelete();
            $table->string('service', 16); // food | grocery | ride
            $table->unsignedTinyInteger('day_of_week')->nullable(); // null = all days
            $table->time('starts_at');
            $table->time('ends_at');
            $table->decimal('radius_km', 6, 2);
            $table->boolean('cod_enabled')->default(true);
            $table->boolean('online_enabled')->default(true);
            $table->string('label')->nullable();
            $table->unsignedSmallInteger('priority')->default(100);
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['zone_id', 'service', 'is_active'], 'zone_time_bands_zone_service_active_idx');
            $table->index(['zone_id', 'service', 'day_of_week', 'starts_at'], 'zone_time_bands_lookup_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('zone_time_bands');
    }
};
