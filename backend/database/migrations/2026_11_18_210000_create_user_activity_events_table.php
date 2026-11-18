<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Customer activity stream feeding the AI recommendation engine (§7.1/§8.2):
 * views, searches, add-to-cart and server-recorded order events.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('user_activity_events')) {
            return;
        }

        Schema::create('user_activity_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('type', 20); // view|search|add_to_cart|order
            $table->string('entity_type', 30)->nullable(); // product|restaurant|store|category|query|order
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->string('vertical', 20)->nullable(); // food|grocery|rides
            $table->json('meta')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['user_id', 'type', 'created_at']);
            $table->index(['entity_type', 'entity_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_activity_events');
    }
};
