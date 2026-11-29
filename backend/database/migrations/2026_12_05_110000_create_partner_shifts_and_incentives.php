<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * R4-9a/b/c: partner shift slots (bookable windows per zone + service) with
 * optional `slot_fee` so scheduled-delivery slots are paid up front; shift
 * bookings that track a partner's commitment and the admin-approval cycle
 * for going offline mid-shift; incentive rules and per-partner award
 * events that back the Zomato-style "complete N orders, earn ₹X" display.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('partner_shift_slots', function (Blueprint $table) {
            $table->id();
            $table->date('shift_date');
            $table->foreignId('zone_id')->nullable()->constrained('zones')->nullOnDelete();
            $table->string('service', 16); // food | grocery | ride
            $table->time('starts_at');
            $table->time('ends_at');
            $table->unsignedSmallInteger('capacity')->default(50);
            $table->decimal('slot_fee', 10, 2)->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['shift_date', 'zone_id', 'service'], 'partner_shift_slots_lookup_idx');
        });

        Schema::create('partner_shift_bookings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shift_id')->constrained('partner_shift_slots')->cascadeOnDelete();
            $table->string('party_type', 16); // delivery_partner | driver
            $table->unsignedBigInteger('subject_id'); // DeliveryPartner.id or Driver.id
            $table->decimal('fee_paid', 10, 2)->default(0);
            $table->string('payment_reference', 128)->nullable();
            $table->string('status', 24)->default('booked'); // booked | cancelled | no_show | completed
            $table->string('cancelled_reason', 255)->nullable();
            $table->boolean('admin_approved_offline')->nullable(); // null = not requested, true/false = decided
            $table->string('offline_reason', 255)->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->index(['shift_id', 'status'], 'partner_shift_bookings_shift_idx');
            $table->index(['party_type', 'subject_id', 'created_at'], 'partner_shift_bookings_party_idx');
            $table->unique(['shift_id', 'party_type', 'subject_id'], 'partner_shift_bookings_unique');
        });

        Schema::create('incentive_rules', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->date('effective_from');
            $table->date('effective_until')->nullable();
            $table->foreignId('zone_id')->nullable()->constrained('zones')->nullOnDelete();
            $table->string('service', 16); // food | grocery | ride
            $table->string('trigger', 32); // orders_completed | earnings_crossed | on_time_streak
            $table->decimal('threshold', 10, 2);
            $table->decimal('bonus_amount', 10, 2);
            $table->decimal('weather_multiplier', 4, 2)->default(1.0);
            $table->decimal('festival_multiplier', 4, 2)->default(1.0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['service', 'is_active', 'effective_from']);
        });

        Schema::create('incentive_award_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rule_id')->constrained('incentive_rules')->cascadeOnDelete();
            $table->string('party_type', 16);
            $table->unsignedBigInteger('subject_id');
            $table->timestamp('awarded_at');
            $table->decimal('amount', 10, 2);
            $table->json('calc_meta')->nullable();
            $table->timestamps();

            $table->unique(['rule_id', 'party_type', 'subject_id', 'awarded_at'], 'incentive_awards_unique');
            $table->index(['party_type', 'subject_id', 'awarded_at'], 'incentive_awards_party_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('incentive_award_events');
        Schema::dropIfExists('incentive_rules');
        Schema::dropIfExists('partner_shift_bookings');
        Schema::dropIfExists('partner_shift_slots');
    }
};
