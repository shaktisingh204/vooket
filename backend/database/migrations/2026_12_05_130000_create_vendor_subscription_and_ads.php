<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * R4-4: vendor subscription plans + ad campaigns. A vendor subscribes to a
 * plan for feature unlocks (priority ranking, growth tools); on top of the
 * plan they fund ad campaigns (search boost, homepage cards, category
 * spotlights) tracked impression-by-impression so a sponsored order can
 * carry a `source_campaign_id` and the customer tracking page surface a
 * truthful "Sponsored" chip.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vendor_subscription_plans', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug', 64)->unique();
            $table->decimal('monthly_price', 10, 2);
            $table->decimal('annual_price', 10, 2)->nullable();
            $table->json('features')->nullable(); // {ad_impressions: 5000, priority_rank: 2, growth_tools: true}
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('vendor_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vendor_id')->constrained('vendors')->cascadeOnDelete();
            $table->foreignId('plan_id')->constrained('vendor_subscription_plans')->restrictOnDelete();
            $table->timestamp('starts_at');
            $table->timestamp('ends_at')->nullable();
            $table->string('status', 24)->default('active'); // active | past_due | cancelled
            $table->boolean('autopay')->default(true);
            $table->timestamps();

            $table->index(['vendor_id', 'status']);
        });

        Schema::create('vendor_ad_campaigns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vendor_id')->constrained('vendors')->cascadeOnDelete();
            $table->foreignId('outlet_id')->nullable(); // restaurants.id or stores.id; polymorphic in service layer
            $table->string('type', 32); // search_boost | homepage_card | category_spotlight
            $table->decimal('budget', 10, 2);
            $table->decimal('cpm', 10, 2)->nullable();
            $table->decimal('cpc', 10, 2)->nullable();
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->string('status', 24)->default('pending_approval'); // pending_approval | active | paused | completed | rejected
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'starts_at', 'ends_at']);
        });

        Schema::create('vendor_ad_impressions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('campaign_id')->constrained('vendor_ad_campaigns')->cascadeOnDelete();
            $table->string('surface', 32); // home | search | category
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('event', 16); // impression | click | order
            $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->decimal('cost', 10, 4)->default(0);
            $table->timestamp('occurred_at');
            $table->timestamps();

            $table->index(['campaign_id', 'event', 'occurred_at']);
        });

        // R4-4: order placements originating from a sponsored surface carry
        // the attribution so the customer tracking page can show "Sponsored".
        Schema::table('orders', function (Blueprint $table) {
            if (! Schema::hasColumn('orders', 'source_campaign_id')) {
                $table->foreignId('source_campaign_id')->nullable()->after('vendor_id')->constrained('vendor_ad_campaigns')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            if (Schema::hasColumn('orders', 'source_campaign_id')) {
                $table->dropForeign(['source_campaign_id']);
                $table->dropColumn('source_campaign_id');
            }
        });

        Schema::dropIfExists('vendor_ad_impressions');
        Schema::dropIfExists('vendor_ad_campaigns');
        Schema::dropIfExists('vendor_subscriptions');
        Schema::dropIfExists('vendor_subscription_plans');
    }
};
