<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('voice_prompt_audios', function (Blueprint $table) {
            $table->id();
            // Lifecycle event the clip plays on, e.g. order.placed, order.ready,
            // ride.arriving. Free-form so new events can be added without a
            // migration; validated against NotificationTemplateCatalog in the
            // controller.
            $table->string('event', 80);
            // Who this clip is for. 'all' plays for every role whose template
            // references this event.
            $table->string('audience', 32)->default('all');
            // Optional locale hint. null means the clip is language-neutral
            // (tone, chime, etc.) and can play for any locale.
            $table->string('locale', 8)->nullable();
            // Short label shown in admin and in the app's "pick a voice"
            // picker — Shakti's ask was that vendor/partner can pick between
            // 2-3 clips per event, so the label has to make sense to them.
            $table->string('label', 120);
            // Public URL to the stored audio. Files live under storage/app/
            // public/voice-prompts via the "public" disk, served through
            // /storage/.
            $table->string('audio_url', 500);
            $table->unsignedInteger('duration_ms')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('uploaded_by')->nullable();
            $table->timestamps();

            $table->index(['event', 'audience', 'locale', 'is_active'], 'voice_prompts_lookup');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('voice_prompt_audios');
    }
};
