<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * R4-11: audit + session state for masked IVR calls. One row per call
 * initiated through the Exotel (or stand-in) provider. `provider_session_id`
 * is the vendor's reference; `caller_number` and `callee_number` are the
 * real numbers kept server-side only — API responses expose the proxy.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('masked_call_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->foreignId('ride_id')->nullable();
            $table->foreignId('caller_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('callee_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('provider', 32)->default('stub'); // exotel | stub
            $table->string('provider_session_id', 128)->nullable();
            $table->string('proxy_number', 32)->nullable();
            $table->string('caller_number', 32); // real
            $table->string('callee_number', 32); // real
            $table->timestamp('started_at')->useCurrent();
            $table->timestamp('ended_at')->nullable();
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->string('status', 24)->default('initiated'); // initiated | connected | completed | failed
            $table->timestamps();

            $table->index(['order_id', 'started_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('masked_call_sessions');
    }
};
