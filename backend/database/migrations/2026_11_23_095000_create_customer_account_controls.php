<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Customer account controls for the admin panel.
 *
 * - users.cod_enabled / users.online_enabled: per-customer payment
 *   permissions. Both default to enabled. They are changed only through
 *   CustomerPaymentPermissionService (admin with a mandatory reason, or the
 *   system when an automatic COD rule fires), never through mass assignment.
 * - users.customer_level_override: an admin-pinned tier slug that replaces
 *   the computed rank (null = computed from activity).
 * - customer_account_events: the append-only customer account history shown
 *   on the admin "History" tab. Every admin change to a customer account and
 *   every automatic payment-permission change writes one row with who did
 *   it (actor name snapshot), why, and when.
 * - customer_level_tiers: admin-configurable rank thresholds.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'cod_enabled')) {
                $table->boolean('cod_enabled')->default(true);
            }
            if (! Schema::hasColumn('users', 'online_enabled')) {
                $table->boolean('online_enabled')->default(true);
            }
            if (! Schema::hasColumn('users', 'customer_level_override')) {
                $table->string('customer_level_override', 30)->nullable();
            }
        });

        if (! Schema::hasTable('customer_account_events')) {
            Schema::create('customer_account_events', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('event', 50);
                $table->string('actor_type', 10)->default('admin'); // admin | system
                $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
                // Name and role are snapshotted so the history still says who
                // acted after the staff account is renamed or removed.
                $table->string('actor_name', 150)->nullable();
                $table->string('actor_role', 50)->nullable();
                $table->string('reason', 500)->nullable();
                $table->json('old_values')->nullable();
                $table->json('new_values')->nullable();
                $table->json('meta')->nullable();
                $table->timestamp('created_at')->nullable();

                $table->index(['user_id', 'created_at']);
                $table->index('event');
            });
        }

        if (! Schema::hasTable('customer_level_tiers')) {
            Schema::create('customer_level_tiers', function (Blueprint $table) {
                $table->id();
                $table->string('slug', 30)->unique();
                $table->string('name', 50);
                $table->unsignedInteger('min_completed')->default(0);
                $table->decimal('min_spend', 12, 2)->default(0);
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });

            $now = now();
            DB::table('customer_level_tiers')->insertOrIgnore([
                ['slug' => 'bronze', 'name' => 'Bronze', 'min_completed' => 0, 'min_spend' => 0, 'sort_order' => 1, 'created_at' => $now, 'updated_at' => $now],
                ['slug' => 'silver', 'name' => 'Silver', 'min_completed' => 5, 'min_spend' => 1000, 'sort_order' => 2, 'created_at' => $now, 'updated_at' => $now],
                ['slug' => 'gold', 'name' => 'Gold', 'min_completed' => 20, 'min_spend' => 5000, 'sort_order' => 3, 'created_at' => $now, 'updated_at' => $now],
                ['slug' => 'platinum', 'name' => 'Platinum', 'min_completed' => 50, 'min_spend' => 15000, 'sort_order' => 4, 'created_at' => $now, 'updated_at' => $now],
            ]);
        }

        $this->createAppendOnlyTriggers();
    }

    public function down(): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::unprepared('DROP TRIGGER IF EXISTS `customer_account_events_append_only_update`');
        }

        Schema::dropIfExists('customer_level_tiers');
        Schema::dropIfExists('customer_account_events');

        Schema::table('users', function (Blueprint $table) {
            foreach (['cod_enabled', 'online_enabled', 'customer_level_override'] as $column) {
                if (Schema::hasColumn('users', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }

    /**
     * History rows are evidence: on MySQL an UPDATE is refused at the
     * database. Deletes stay possible only through the users FK cascade
     * (account erasure), which the model layer never issues directly.
     */
    private function createAppendOnlyTriggers(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        DB::unprepared('DROP TRIGGER IF EXISTS `customer_account_events_append_only_update`');

        try {
            DB::unprepared("CREATE TRIGGER `customer_account_events_append_only_update` BEFORE UPDATE ON `customer_account_events` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'customer_account_events rows are append-only'");
        } catch (QueryException $exception) {
            // Managed MySQL with binary logging refuses trigger creation for
            // non-SUPER users (1419/1227/1142). The model layer still keeps
            // history rows append-only, so the deploy must not fail here.
            if (! in_array((int) ($exception->errorInfo[1] ?? 0), [1419, 1227, 1142], true)) {
                throw $exception;
            }

            Log::warning("Append-only trigger for customer_account_events was not created: {$exception->getMessage()}");
        }
    }
};
