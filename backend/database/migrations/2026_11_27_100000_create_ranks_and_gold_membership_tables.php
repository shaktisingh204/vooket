<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Ranks and Vooket Gold membership.
 *
 * - customer_level_tiers: + benefits (list of plain-text perks shown on the
 *   customer rank chart) and an optional badge colour.
 * - delivery_partner_rank_tiers: admin-configurable delivery partner ranks
 *   reached by completed deliveries, rating and on-time percentage, with an
 *   earning incentive % and a dispatch priority as benefits.
 * - delivery_partners.rank_override: an admin-pinned partner rank slug.
 * - membership_plans: Gold plans (price, validity, order limit, free delivery
 *   threshold, extra discount, caps, rank eligibility and per-rank extra
 *   discount, zones).
 * - customer_memberships: one row per activation (wallet purchase or admin
 *   grant) with a frozen copy of the plan it was bought on.
 * - orders.gold_discount / carts.gold_discount: the separate "Gold discount"
 *   bill line, and orders.customer_membership_id for the order limit.
 *
 * Every change is additive; existing rows keep their behaviour.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_level_tiers', function (Blueprint $table) {
            if (! Schema::hasColumn('customer_level_tiers', 'benefits')) {
                $table->json('benefits')->nullable();
            }
            if (! Schema::hasColumn('customer_level_tiers', 'color')) {
                $table->string('color', 20)->nullable();
            }
        });

        if (! Schema::hasTable('delivery_partner_rank_tiers')) {
            Schema::create('delivery_partner_rank_tiers', function (Blueprint $table) {
                $table->id();
                $table->string('slug', 30)->unique();
                $table->string('name', 50);
                $table->unsignedInteger('min_deliveries')->default(0);
                $table->decimal('min_rating', 3, 2)->default(0);
                $table->decimal('min_on_time_percent', 5, 2)->default(0);
                $table->decimal('incentive_percent', 5, 2)->default(0);
                $table->unsignedSmallInteger('dispatch_priority')->default(0);
                $table->json('benefits')->nullable();
                $table->string('color', 20)->nullable();
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });

            $now = now();
            DB::table('delivery_partner_rank_tiers')->insertOrIgnore([
                ['slug' => 'starter', 'name' => 'Starter', 'min_deliveries' => 0, 'min_rating' => 0, 'min_on_time_percent' => 0, 'incentive_percent' => 0, 'dispatch_priority' => 0, 'sort_order' => 1, 'created_at' => $now, 'updated_at' => $now],
                ['slug' => 'pro', 'name' => 'Pro', 'min_deliveries' => 100, 'min_rating' => 4.2, 'min_on_time_percent' => 80, 'incentive_percent' => 2, 'dispatch_priority' => 1, 'sort_order' => 2, 'created_at' => $now, 'updated_at' => $now],
                ['slug' => 'elite', 'name' => 'Elite', 'min_deliveries' => 500, 'min_rating' => 4.6, 'min_on_time_percent' => 90, 'incentive_percent' => 5, 'dispatch_priority' => 2, 'sort_order' => 3, 'created_at' => $now, 'updated_at' => $now],
            ]);
        }

        Schema::table('delivery_partners', function (Blueprint $table) {
            if (! Schema::hasColumn('delivery_partners', 'rank_override')) {
                $table->string('rank_override', 30)->nullable();
            }
        });

        if (! Schema::hasTable('membership_plans')) {
            Schema::create('membership_plans', function (Blueprint $table) {
                $table->id();
                $table->string('name', 80);
                $table->string('description', 500)->nullable();
                $table->decimal('price', 10, 2)->default(0);
                $table->unsignedSmallInteger('validity_days');
                // Orders that get Gold benefits during one activation (null = no limit).
                $table->unsignedInteger('order_limit')->nullable();
                // Free delivery on orders at or above this item total (null = no free delivery).
                $table->decimal('free_delivery_min_order', 10, 2)->nullable();
                $table->decimal('discount_percent', 5, 2)->default(0);
                $table->decimal('max_discount_per_order', 10, 2)->nullable();
                $table->decimal('min_order_value', 10, 2)->default(0);
                // Purchase requirements.
                $table->unsignedInteger('min_completed_orders')->default(0);
                $table->string('min_rank', 30)->nullable();
                // [{rank: slug, extra_discount_percent: n}]
                $table->json('rank_discounts')->nullable();
                // Customer ranks that get this plan's benefits without buying it.
                $table->json('included_ranks')->nullable();
                // Service zones the plan runs in (null = every zone).
                $table->json('zone_ids')->nullable();
                $table->json('features')->nullable();
                $table->boolean('is_active')->default(true);
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('customer_memberships')) {
            Schema::create('customer_memberships', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('membership_plan_id')->nullable()->constrained('membership_plans')->nullOnDelete();
                $table->string('status', 20)->default('active'); // active | cancelled
                $table->string('source', 20); // wallet | admin
                $table->decimal('amount_paid', 10, 2)->default(0);
                $table->timestamp('starts_at');
                $table->timestamp('expires_at');
                $table->foreignId('wallet_transaction_id')->nullable()->constrained('wallet_transactions')->nullOnDelete();
                $table->foreignId('granted_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('reason', 500)->nullable();
                $table->timestamp('cancelled_at')->nullable();
                $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('cancel_reason', 500)->nullable();
                $table->json('plan_snapshot');
                $table->string('idempotency_key', 100)->nullable()->unique();
                $table->timestamps();

                $table->index(['user_id', 'status', 'expires_at']);
            });
        }

        Schema::table('orders', function (Blueprint $table) {
            if (! Schema::hasColumn('orders', 'gold_discount')) {
                $table->decimal('gold_discount', 10, 2)->default(0);
            }
            if (! Schema::hasColumn('orders', 'customer_membership_id')) {
                $table->unsignedBigInteger('customer_membership_id')->nullable()->index();
            }
        });

        Schema::table('carts', function (Blueprint $table) {
            if (! Schema::hasColumn('carts', 'gold_discount')) {
                $table->decimal('gold_discount', 10, 2)->default(0);
            }
        });
    }

    public function down(): void
    {
        Schema::table('carts', function (Blueprint $table) {
            if (Schema::hasColumn('carts', 'gold_discount')) {
                $table->dropColumn('gold_discount');
            }
        });

        Schema::table('orders', function (Blueprint $table) {
            if (Schema::hasColumn('orders', 'customer_membership_id')) {
                $table->dropIndex(['customer_membership_id']);
                $table->dropColumn('customer_membership_id');
            }
            if (Schema::hasColumn('orders', 'gold_discount')) {
                $table->dropColumn('gold_discount');
            }
        });

        Schema::dropIfExists('customer_memberships');
        Schema::dropIfExists('membership_plans');

        Schema::table('delivery_partners', function (Blueprint $table) {
            if (Schema::hasColumn('delivery_partners', 'rank_override')) {
                $table->dropColumn('rank_override');
            }
        });

        Schema::dropIfExists('delivery_partner_rank_tiers');

        Schema::table('customer_level_tiers', function (Blueprint $table) {
            foreach (['benefits', 'color'] as $column) {
                if (Schema::hasColumn('customer_level_tiers', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
