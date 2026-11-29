<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * R4-12: first-class dark-store entity + a `dark_store_operator` role.
 *
 * Today the concept lives inside Vendor (via `is_dark_store`); this
 * migration introduces a sibling entity so a dark store can have its own
 * manager account, its own service-area polygon inside a zone, and its own
 * roster of partners handled by a dedicated operator role. The operator
 * dashboard (admin UI) is a follow-up; this cut lands the data model and
 * the role so downstream features (shift rosters, auto-assignment) can
 * attach cleanly.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dark_stores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vendor_id')->nullable()->constrained('vendors')->nullOnDelete();
            $table->foreignId('zone_id')->nullable()->constrained('zones')->nullOnDelete();
            $table->string('name');
            $table->string('code', 32)->unique();
            $table->string('phone', 20)->nullable();
            $table->text('address')->nullable();
            $table->decimal('center_latitude', 10, 7)->nullable();
            $table->decimal('center_longitude', 10, 7)->nullable();
            $table->decimal('service_radius_km', 6, 2)->nullable();
            $table->json('polygon')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index('zone_id');
        });

        Schema::create('dark_store_staff', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dark_store_id')->constrained('dark_stores')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('role', 32)->default('operator'); // operator | picker | packer
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['dark_store_id', 'user_id'], 'dark_store_staff_unique');
        });

        // Seed the operator role so admin-onboarding can assign it without a
        // second migration.
        DB::table('roles')->insertOrIgnore([
            'slug' => 'dark_store_operator',
            'name' => 'Dark store operator',
            'is_system' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('dark_store_staff');
        Schema::dropIfExists('dark_stores');

        DB::table('roles')->where('slug', 'dark_store_operator')->delete();
    }
};
