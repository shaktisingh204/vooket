<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Rank benefits that do something, and rider (ride driver) ranks.
 *
 * - customer_level_tiers: per-rank member discount % with a per-order cap,
 *   a free delivery threshold and a priority support flag. The discount is
 *   its own "<Rank> member discount" bill line (orders.rank_discount /
 *   carts.rank_discount).
 * - driver_rank_tiers: admin-configurable ride driver ranks reached by
 *   completed rides, rating, acceptance % and a maximum cancellation %, with
 *   an incentive % on ride earnings and a dispatch priority.
 * - drivers.rank_override: an admin-pinned driver rank slug.
 *
 * Suggested benefit texts and conservative values are filled in only on the
 * default ranks (by key) whose benefits an admin has not written yet, so a
 * configured ladder is never overwritten. Every change is additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_level_tiers', function (Blueprint $table) {
            if (! Schema::hasColumn('customer_level_tiers', 'discount_percent')) {
                $table->decimal('discount_percent', 5, 2)->default(0);
            }
            if (! Schema::hasColumn('customer_level_tiers', 'max_discount')) {
                // Per-order cap on the member discount (null = no cap).
                $table->decimal('max_discount', 10, 2)->nullable();
            }
            if (! Schema::hasColumn('customer_level_tiers', 'free_delivery_min_order')) {
                // Free delivery on orders at or above this item total (null = none).
                $table->decimal('free_delivery_min_order', 10, 2)->nullable();
            }
            if (! Schema::hasColumn('customer_level_tiers', 'priority_support')) {
                $table->boolean('priority_support')->default(false);
            }
        });

        Schema::table('orders', function (Blueprint $table) {
            if (! Schema::hasColumn('orders', 'rank_discount')) {
                $table->decimal('rank_discount', 10, 2)->default(0);
            }
        });

        Schema::table('carts', function (Blueprint $table) {
            if (! Schema::hasColumn('carts', 'rank_discount')) {
                $table->decimal('rank_discount', 10, 2)->default(0);
            }
        });

        $now = now();

        if (! Schema::hasTable('driver_rank_tiers')) {
            Schema::create('driver_rank_tiers', function (Blueprint $table) {
                $table->id();
                $table->string('slug', 30)->unique();
                $table->string('name', 50);
                $table->unsignedInteger('min_rides')->default(0);
                $table->decimal('min_rating', 3, 2)->default(0);
                $table->decimal('min_acceptance_percent', 5, 2)->default(0);
                // A driver above this share of released (cancelled) rides
                // does not reach the rank. 100 = no limit.
                $table->decimal('max_cancellation_percent', 5, 2)->default(100);
                $table->decimal('incentive_percent', 5, 2)->default(0);
                $table->unsignedSmallInteger('dispatch_priority')->default(0);
                $table->json('benefits')->nullable();
                $table->string('color', 20)->nullable();
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });

            DB::table('driver_rank_tiers')->insertOrIgnore([
                [
                    'slug' => 'starter', 'name' => 'Starter', 'min_rides' => 0, 'min_rating' => 0, 'min_acceptance_percent' => 0,
                    'max_cancellation_percent' => 100, 'incentive_percent' => 0, 'dispatch_priority' => 0, 'color' => '#94a3b8', 'sort_order' => 1,
                    'benefits' => json_encode([
                        'Standard ride earnings',
                        'Reach Pro at 100 completed rides with a 4.3 rating',
                    ]),
                    'created_at' => $now, 'updated_at' => $now,
                ],
                [
                    'slug' => 'pro', 'name' => 'Pro', 'min_rides' => 100, 'min_rating' => 4.3, 'min_acceptance_percent' => 70,
                    'max_cancellation_percent' => 10, 'incentive_percent' => 2, 'dispatch_priority' => 1, 'color' => '#2563eb', 'sort_order' => 2,
                    'benefits' => json_encode([
                        '+2% bonus on every ride earning',
                        'Ride requests reach you before Starter drivers at the same distance',
                    ]),
                    'created_at' => $now, 'updated_at' => $now,
                ],
                [
                    'slug' => 'elite', 'name' => 'Elite', 'min_rides' => 500, 'min_rating' => 4.6, 'min_acceptance_percent' => 85,
                    'max_cancellation_percent' => 5, 'incentive_percent' => 4, 'dispatch_priority' => 2, 'color' => '#7c3aed', 'sort_order' => 3,
                    'benefits' => json_encode([
                        '+4% bonus on every ride earning',
                        'First in line for ride requests at the same distance',
                    ]),
                    'created_at' => $now, 'updated_at' => $now,
                ],
            ]);
        }

        Schema::table('drivers', function (Blueprint $table) {
            if (! Schema::hasColumn('drivers', 'rank_override')) {
                $table->string('rank_override', 30)->nullable();
            }
        });

        $this->seedCustomerBenefits($now);
        $this->seedPartnerBenefits($now);
    }

    public function down(): void
    {
        Schema::table('drivers', function (Blueprint $table) {
            if (Schema::hasColumn('drivers', 'rank_override')) {
                $table->dropColumn('rank_override');
            }
        });

        Schema::dropIfExists('driver_rank_tiers');

        foreach (['carts', 'orders'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                if (Schema::hasColumn($tableName, 'rank_discount')) {
                    $table->dropColumn('rank_discount');
                }
            });
        }

        Schema::table('customer_level_tiers', function (Blueprint $table) {
            foreach (['discount_percent', 'max_discount', 'free_delivery_min_order', 'priority_support'] as $column) {
                if (Schema::hasColumn('customer_level_tiers', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }

    /**
     * Suggested customer rank benefits. Bronze (everyone) gets nothing extra,
     * so a new customer's prices do not change. The discount, cap, free
     * delivery and priority support values are shown on the rank chart on
     * their own; the benefit lines add what those values do not say.
     */
    private function seedCustomerBenefits(mixed $now): void
    {
        $suggested = [
            'bronze' => [
                'values' => ['discount_percent' => 0, 'max_discount' => null, 'free_delivery_min_order' => null, 'priority_support' => false],
                'benefits' => ['Every completed order and ride counts towards your next rank', 'All regular Vooket offers and coupons'],
            ],
            'silver' => [
                'values' => ['discount_percent' => 2, 'max_discount' => 20, 'free_delivery_min_order' => null, 'priority_support' => false],
                'benefits' => ['Member discount is applied automatically at checkout, no code needed', 'Works together with coupons and Vooket Gold'],
            ],
            'gold' => [
                'values' => ['discount_percent' => 3, 'max_discount' => 40, 'free_delivery_min_order' => 499, 'priority_support' => false],
                'benefits' => ['Member discount and free delivery are applied automatically at checkout', 'Works together with coupons and Vooket Gold'],
            ],
            'platinum' => [
                'values' => ['discount_percent' => 5, 'max_discount' => 60, 'free_delivery_min_order' => 299, 'priority_support' => true],
                'benefits' => ['Member discount and free delivery are applied automatically at checkout', 'Your support tickets are answered first'],
            ],
        ];

        foreach ($suggested as $slug => $row) {
            DB::table('customer_level_tiers')
                ->where('slug', $slug)
                ->whereNull('benefits')
                ->update([...$row['values'], 'benefits' => json_encode($row['benefits']), 'updated_at' => $now]);
        }
    }

    /**
     * Suggested benefit texts for the default delivery partner ranks. Their
     * incentive % and dispatch priority were seeded when ranks were added.
     */
    private function seedPartnerBenefits(mixed $now): void
    {
        if (! Schema::hasTable('delivery_partner_rank_tiers')) {
            return;
        }

        $suggested = [
            'starter' => ['Standard delivery earnings', 'Reach Pro at 100 deliveries, a 4.2 rating and 80% on time'],
            'pro' => ['Rank bonus on every delivery earning', 'Orders reach you before Starter partners at the same distance'],
            'elite' => ['Highest rank bonus on every delivery earning', 'First in line for new orders at the same distance'],
        ];

        foreach ($suggested as $slug => $benefits) {
            DB::table('delivery_partner_rank_tiers')
                ->where('slug', $slug)
                ->whereNull('benefits')
                ->update(['benefits' => json_encode($benefits), 'updated_at' => $now]);
        }
    }
};
