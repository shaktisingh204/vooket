<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Delivery partner and ride driver penalties (client round 4).
 *
 * - partner_penalty_reasons: admin-managed list of reasons (add / edit /
 *   disable), each with a default fixed amount or a percentage of the job's
 *   earning, and an optional automatic trigger. The suggested defaults are
 *   seeded here (idempotently, by `code`) so every environment starts with
 *   them; automatic charging stays off until an admin switches it on.
 * - partner_penalties: one row per charge. The amount and attribution are
 *   write-once; a waiver only moves the status and credits back what was
 *   recovered. `event_key` is unique so an automatic trigger charges one
 *   event at most once.
 * - partner_penalties.* permissions for the admin panel.
 * - app_settings partner_penalties.auto_penalties_enabled (default off).
 */
return new class extends Migration
{
    /** @var list<string> */
    private array $actions = ['view', 'create', 'update', 'delete', 'approve', 'cancel', 'refund', 'adjust', 'export'];

    public function up(): void
    {
        if (! Schema::hasTable('partner_penalty_reasons')) {
            Schema::create('partner_penalty_reasons', function (Blueprint $table) {
                $table->id();
                $table->string('code', 60)->unique();
                $table->string('label', 120);
                $table->string('description', 500)->nullable();
                $table->string('applies_to', 20)->default('all'); // delivery_partner | driver | all
                $table->string('charge_type', 10)->default('fixed'); // fixed | percent
                $table->decimal('amount', 10, 2)->default(0);
                $table->decimal('min_amount', 10, 2)->nullable();
                $table->decimal('max_amount', 10, 2)->nullable();
                $table->boolean('is_enabled')->default(true);
                $table->boolean('requires_note')->default(false);
                // Automatic trigger this reason can be charged by (null = manual only).
                $table->string('auto_trigger', 40)->nullable();
                $table->boolean('auto_apply')->default(false);
                $table->boolean('is_system')->default(false);
                $table->unsignedInteger('sort_order')->default(0);
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['is_enabled', 'sort_order']);
            });
        }

        if (! Schema::hasTable('partner_penalties')) {
            Schema::create('partner_penalties', function (Blueprint $table) {
                $table->id();
                $table->string('penalty_number', 40)->unique();
                $table->string('party_type', 20); // delivery_partner | driver
                $table->foreignId('delivery_partner_id')->nullable()->constrained('delivery_partners')->cascadeOnDelete();
                $table->foreignId('driver_id')->nullable()->constrained('drivers')->cascadeOnDelete();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('zone_id')->nullable()->constrained('zones')->nullOnDelete();
                $table->foreignId('reason_id')->nullable()->constrained('partner_penalty_reasons')->nullOnDelete();
                $table->string('reason_code', 60);
                $table->string('reason_label', 120);
                $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
                $table->foreignId('ride_id')->nullable()->constrained('rides')->nullOnDelete();
                // e.g. "ride_release:{ride}:{driver}:{n}" for automatic charges.
                $table->string('event_key', 120)->nullable()->unique();
                $table->string('trigger', 40)->nullable();
                $table->text('description')->nullable();
                $table->decimal('amount', 10, 2);
                $table->decimal('base_amount', 10, 2)->nullable();
                $table->json('rule_snapshot')->nullable();
                $table->string('status', 20)->default('applied'); // applied | waived | reversed
                $table->string('source', 10)->default('admin'); // auto | admin
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('waived_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('waived_reason', 500)->nullable();
                $table->timestamp('waived_at')->nullable();
                $table->timestamps();

                $table->index(['party_type', 'delivery_partner_id', 'status'], 'pp_partner_status_idx');
                $table->index(['party_type', 'driver_id', 'status'], 'pp_driver_status_idx');
                $table->index(['zone_id', 'created_at']);
                $table->index(['reason_code', 'created_at']);
                $table->index(['status', 'created_at']);
            });
        }

        $this->seedDefaultReasons();
        $this->seedSetting();
        $this->seedPermissions();
        $this->createWriteOnceTriggers();
    }

    public function down(): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::unprepared('DROP TRIGGER IF EXISTS `partner_penalties_write_once_update`');
            DB::unprepared('DROP TRIGGER IF EXISTS `partner_penalties_write_once_delete`');
        }

        $permissionIds = DB::table('permissions')->where('module', 'partner_penalties')->pluck('id');
        DB::table('role_permission')->whereIn('permission_id', $permissionIds)->delete();
        DB::table('permissions')->whereIn('id', $permissionIds)->delete();

        DB::table('app_settings')->where('group', 'partner_penalties')->delete();

        Schema::dropIfExists('partner_penalties');
        Schema::dropIfExists('partner_penalty_reasons');
    }

    /**
     * Suggested reasons. insertOrIgnore keeps any reason an admin already
     * edited (matched by code).
     */
    private function seedDefaultReasons(): void
    {
        $now = now();

        $defaults = [
            ['late_pickup', 'Late pickup from restaurant', 'delivery_partner', 'fixed', 20, false, null],
            ['late_delivery', 'Late delivery', 'all', 'fixed', 30, false, null],
            ['rejected_after_accept', 'Order rejected after accepting', 'all', 'fixed', 50, false, 'rejected_after_accept'],
            ['offline_with_active_order', 'Went offline with an active order', 'all', 'fixed', 100, false, 'offline_with_active_order'],
            ['rude_behaviour', 'Customer complaint – rude behaviour', 'all', 'fixed', 100, false, null],
            ['food_damaged', 'Food spilled or damaged', 'delivery_partner', 'fixed', 50, false, null],
            ['fake_delivery', 'Marked delivered without delivering', 'delivery_partner', 'fixed', 200, false, null],
            ['cod_not_deposited', 'COD cash not deposited on time', 'all', 'fixed', 50, false, null],
            ['no_uniform', 'Not wearing uniform / no delivery bag', 'delivery_partner', 'fixed', 20, false, null],
            ['other', 'Other (custom text)', 'all', 'fixed', 0, true, null],
        ];

        $rows = [];

        foreach ($defaults as $index => [$code, $label, $appliesTo, $chargeType, $amount, $requiresNote, $trigger]) {
            $rows[] = [
                'code' => $code,
                'label' => $label,
                'description' => null,
                'applies_to' => $appliesTo,
                'charge_type' => $chargeType,
                'amount' => $amount,
                'min_amount' => null,
                'max_amount' => null,
                'is_enabled' => true,
                'requires_note' => $requiresNote,
                'auto_trigger' => $trigger,
                'auto_apply' => false,
                'is_system' => true,
                'sort_order' => ($index + 1) * 10,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::table('partner_penalty_reasons')->insertOrIgnore($rows);
    }

    private function seedSetting(): void
    {
        if (! Schema::hasTable('app_settings')) {
            return;
        }

        $now = now();

        DB::table('app_settings')->insertOrIgnore([
            'group' => 'partner_penalties',
            'key' => 'auto_penalties_enabled',
            'label' => 'Automatic partner penalties',
            'help_text' => 'Charge delivery partners and riders automatically for reasons that have an automatic trigger. Off by default; penalties are then only applied by an admin.',
            'value' => '0',
            'type' => 'boolean',
            'is_public' => false,
            'sort_order' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * Adds the partner_penalties.* permissions to an environment whose
     * permission catalogue is already seeded (RolePermissionSeeder lists the
     * module for fresh installs).
     */
    private function seedPermissions(): void
    {
        if (! DB::table('permissions')->exists()) {
            return;
        }

        $now = now();

        foreach ($this->actions as $action) {
            DB::table('permissions')->insertOrIgnore([
                'name' => 'Partner_penalties '.ucfirst($action),
                'slug' => "partner_penalties.{$action}",
                'module' => 'partner_penalties',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $superAdmin = DB::table('roles')->where('slug', 'super_admin')->value('id');

        if ($superAdmin === null) {
            return;
        }

        foreach (DB::table('permissions')->where('module', 'partner_penalties')->pluck('id') as $permissionId) {
            DB::table('role_permission')->insertOrIgnore(['role_id' => $superAdmin, 'permission_id' => $permissionId]);
        }
    }

    /**
     * Same database-level guard as vendor_penalties: the recorded amount and
     * attribution never change; only the waiver lifecycle may be written
     * after insert.
     */
    private function createWriteOnceTriggers(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        $lifecycle = ['status', 'waived_by', 'waived_reason', 'waived_at', 'updated_at'];
        $frozen = array_values(array_diff(Schema::getColumnListing('partner_penalties'), $lifecycle));
        $changed = implode(' OR ', array_map(fn (string $column) => "NOT (OLD.`{$column}` <=> NEW.`{$column}`)", $frozen));

        $update = "IF {$changed} THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'partner_penalties: recorded amounts are write-once'; END IF;"
            ." IF NOT (OLD.status = NEW.status OR (OLD.status = 'applied' AND NEW.status IN ('waived', 'reversed'))) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'partner_penalties: lifecycle transition not allowed'; END IF;";

        $this->createTrigger('update', $update);
        $this->createTrigger('delete', "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'partner_penalties rows cannot be deleted; waive the penalty instead';");
    }

    private function createTrigger(string $event, string $body): void
    {
        $name = "partner_penalties_write_once_{$event}";
        $timing = strtoupper($event);

        DB::unprepared("DROP TRIGGER IF EXISTS `{$name}`");

        try {
            DB::unprepared("CREATE TRIGGER `{$name}` BEFORE {$timing} ON `partner_penalties` FOR EACH ROW BEGIN {$body} END");
        } catch (QueryException $exception) {
            $code = (int) ($exception->errorInfo[1] ?? 0);

            if (! in_array($code, [1419, 1227, 1142], true)) {
                throw $exception;
            }

            Log::warning("Write-once trigger {$name} was not created: {$exception->getMessage()}");
        }
    }
};
