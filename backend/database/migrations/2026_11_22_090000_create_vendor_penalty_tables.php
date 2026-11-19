<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Vendor penalty charges (out of stock, store closed, other issues).
 *
 * - vendor_penalty_rules: one admin-editable rule per reason. The defaults are
 *   seeded here (idempotently) so every environment, production included,
 *   starts with the agreed policy.
 * - vendor_penalties: one row per charge. The amount is write-once; a waiver
 *   moves the status and books reversing settlement/wallet entries instead.
 *   `order_key` is unique, so an automatic trigger can charge an order at
 *   most once even under concurrent requests.
 * - vendor_penalties.* permissions for the admin panel.
 */
return new class extends Migration
{
    /** @var list<string> */
    private array $actions = ['view', 'create', 'update', 'delete', 'approve', 'cancel', 'refund', 'adjust', 'export'];

    public function up(): void
    {
        if (! Schema::hasTable('vendor_penalty_rules')) {
            Schema::create('vendor_penalty_rules', function (Blueprint $table) {
                $table->id();
                $table->string('reason', 30)->unique(); // out_of_stock | store_closed | other
                $table->boolean('is_enabled')->default(true);
                $table->string('charge_type', 10)->default('fixed'); // fixed | percent
                $table->decimal('amount', 10, 2)->default(0);
                $table->decimal('min_amount', 10, 2)->nullable();
                $table->decimal('max_amount', 10, 2)->nullable();
                $table->unsignedInteger('free_per_month')->default(0);
                $table->string('applies_to', 10)->default('all'); // food | grocery | all
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('vendor_penalties')) {
            Schema::create('vendor_penalties', function (Blueprint $table) {
                $table->id();
                $table->string('penalty_number', 40)->unique();
                $table->foreignId('vendor_id')->constrained()->cascadeOnDelete();
                $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
                // "order:{id}" for automatic charges; unique so one order is
                // never charged twice by the triggers.
                $table->string('order_key', 64)->nullable()->unique();
                $table->string('reason', 30);
                $table->string('trigger', 40)->nullable();
                $table->string('service', 20)->nullable();
                $table->text('description')->nullable();
                $table->decimal('amount', 10, 2);
                $table->decimal('base_amount', 10, 2)->nullable();
                $table->boolean('is_grace')->default(false);
                $table->json('rule_snapshot')->nullable();
                $table->string('status', 20)->default('applied'); // applied | waived | reversed
                $table->string('source', 10)->default('auto'); // auto | admin
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('waived_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('waived_reason', 500)->nullable();
                $table->timestamp('waived_at')->nullable();
                $table->foreignId('settlement_id')->nullable()->constrained('settlements')->nullOnDelete();
                $table->timestamps();

                $table->index(['vendor_id', 'status']);
                $table->index(['vendor_id', 'reason', 'created_at']);
                $table->index(['reason', 'created_at']);
            });
        }

        $this->seedDefaultRules();
        $this->seedPermissions();
        $this->createWriteOnceTriggers();
    }

    public function down(): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::unprepared('DROP TRIGGER IF EXISTS `vendor_penalties_write_once_update`');
            DB::unprepared('DROP TRIGGER IF EXISTS `vendor_penalties_write_once_delete`');
        }

        $permissionIds = DB::table('permissions')->where('module', 'vendor_penalties')->pluck('id');
        DB::table('role_permission')->whereIn('permission_id', $permissionIds)->delete();
        DB::table('permissions')->whereIn('id', $permissionIds)->delete();

        Schema::dropIfExists('vendor_penalties');
        Schema::dropIfExists('vendor_penalty_rules');
    }

    /**
     * Agreed defaults: out of stock ₹50 per order; store closed 10% of the
     * order value (min ₹50, max ₹200); other issues charged by hand (₹0 rule).
     * insertOrIgnore keeps any rule an admin already edited.
     */
    private function seedDefaultRules(): void
    {
        $now = now();

        DB::table('vendor_penalty_rules')->insertOrIgnore([
            [
                'reason' => 'out_of_stock',
                'is_enabled' => true,
                'charge_type' => 'fixed',
                'amount' => 50,
                'min_amount' => null,
                'max_amount' => null,
                'free_per_month' => 0,
                'applies_to' => 'all',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'reason' => 'store_closed',
                'is_enabled' => true,
                'charge_type' => 'percent',
                'amount' => 10,
                'min_amount' => 50,
                'max_amount' => 200,
                'free_per_month' => 0,
                'applies_to' => 'all',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'reason' => 'other',
                'is_enabled' => true,
                'charge_type' => 'fixed',
                'amount' => 0,
                'min_amount' => null,
                'max_amount' => null,
                'free_per_month' => 0,
                'applies_to' => 'all',
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);
    }

    /**
     * Adds the vendor_penalties.* permissions to an environment whose
     * permission catalogue is already seeded (RolePermissionSeeder lists the
     * module for fresh installs), so they can be granted from the roles screen.
     */
    private function seedPermissions(): void
    {
        if (! DB::table('permissions')->exists()) {
            return;
        }

        $now = now();

        foreach ($this->actions as $action) {
            DB::table('permissions')->insertOrIgnore([
                'name' => 'Vendor_penalties '.ucfirst($action),
                'slug' => "vendor_penalties.{$action}",
                'module' => 'vendor_penalties',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $superAdmin = DB::table('roles')->where('slug', 'super_admin')->value('id');

        if ($superAdmin === null) {
            return;
        }

        foreach (DB::table('permissions')->where('module', 'vendor_penalties')->pluck('id') as $permissionId) {
            DB::table('role_permission')->insertOrIgnore(['role_id' => $superAdmin, 'permission_id' => $permissionId]);
        }
    }

    /**
     * Same database-level guard as the other finance tables: the recorded
     * amount and attribution never change; only the waiver lifecycle and the
     * first settlement link may be written after insert.
     */
    private function createWriteOnceTriggers(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        $lifecycle = ['status', 'waived_by', 'waived_reason', 'waived_at', 'settlement_id', 'updated_at'];
        $frozen = array_values(array_diff(Schema::getColumnListing('vendor_penalties'), $lifecycle));
        $changed = implode(' OR ', array_map(fn (string $column) => "NOT (OLD.`{$column}` <=> NEW.`{$column}`)", $frozen));

        $update = "IF {$changed} THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'vendor_penalties: recorded amounts are write-once'; END IF;"
            ." IF NOT (OLD.status = NEW.status OR (OLD.status = 'applied' AND NEW.status IN ('waived', 'reversed'))) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'vendor_penalties: lifecycle transition not allowed'; END IF;"
            ." IF NOT (OLD.settlement_id IS NULL OR OLD.settlement_id <=> NEW.settlement_id) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'vendor_penalties: settlement link is write-once'; END IF;";

        $this->createTrigger('update', $update);
        $this->createTrigger('delete', "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'vendor_penalties rows cannot be deleted; waive the penalty instead';");
    }

    private function createTrigger(string $event, string $body): void
    {
        $name = "vendor_penalties_write_once_{$event}";
        $timing = strtoupper($event);

        DB::unprepared("DROP TRIGGER IF EXISTS `{$name}`");

        try {
            DB::unprepared("CREATE TRIGGER `{$name}` BEFORE {$timing} ON `vendor_penalties` FOR EACH ROW BEGIN {$body} END");
        } catch (QueryException $exception) {
            $code = (int) ($exception->errorInfo[1] ?? 0);

            if (! in_array($code, [1419, 1227, 1142], true)) {
                throw $exception;
            }

            Log::warning("Write-once trigger {$name} was not created: {$exception->getMessage()}");
        }
    }
};
