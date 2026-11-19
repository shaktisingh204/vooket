<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Status log for payments, refunds, payouts and settlements, plus the
 * database-level half of their write-once rules (the model half is
 * GuardsFinancialRecord / WriteOnceRecord).
 *
 * On MySQL/MariaDB:
 * - financial_status_logs, settlement_items and payment_transactions refuse
 *   every UPDATE and DELETE;
 * - payments, refunds and payouts refuse a change to a recorded amount (a
 *   NULL amount may be filled once) and every DELETE;
 * - settlements refuse DELETE and any change to the totals that are fixed at
 *   creation (incentives, bonuses, adjustments). Their running totals are
 *   recomputed from their immutable items by Settlement::recalculateTotals().
 *
 * TRUNCATE (finance:reset) and foreign-key cascades do not fire triggers.
 * SQLite (the test database) is skipped; the model guards are tested there.
 */
return new class extends Migration
{
    /** @var list<string> */
    private array $immutableTables = ['financial_status_logs', 'settlement_items', 'payment_transactions'];

    /**
     * table => SQL condition that must hold on every UPDATE.
     *
     * @var array<string, string>
     */
    private array $guardedTables = [
        'payments' => '(OLD.`amount` <=> NEW.`amount`) AND (OLD.`currency` <=> NEW.`currency`) AND (OLD.`amount_paise` IS NULL OR OLD.`amount_paise` <=> NEW.`amount_paise`)',
        'refunds' => '(OLD.`amount` <=> NEW.`amount`) AND (OLD.`currency` <=> NEW.`currency`)',
        'payouts' => '(OLD.`amount` <=> NEW.`amount`) AND (OLD.`currency` <=> NEW.`currency`)',
        'settlements' => '(OLD.`total_incentives` <=> NEW.`total_incentives`) AND (OLD.`total_bonuses` <=> NEW.`total_bonuses`) AND (OLD.`total_adjustments` <=> NEW.`total_adjustments`)',
    ];

    public function up(): void
    {
        Schema::create('financial_status_logs', function (Blueprint $table) {
            $table->id();
            $table->string('subject_type');
            $table->unsignedBigInteger('subject_id');
            $table->string('from_status', 40)->nullable();
            $table->string('to_status', 40);
            $table->string('reason')->nullable();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->json('context')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['subject_type', 'subject_id']);
        });

        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        foreach ($this->immutableTables as $table) {
            if (Schema::hasTable($table)) {
                $this->createTrigger($table, 'update', "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$table} rows are write-once; post a correcting entry';");
                $this->createTrigger($table, 'delete', "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$table} rows cannot be deleted';");
            }
        }

        foreach ($this->guardedTables as $table => $condition) {
            if (Schema::hasTable($table)) {
                $this->createTrigger($table, 'update', "IF NOT ({$condition}) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$table}: recorded amounts are write-once; post a correcting entry'; END IF;");
                $this->createTrigger($table, 'delete', "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$table} rows cannot be deleted';");
            }
        }
    }

    public function down(): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            foreach ([...$this->immutableTables, ...array_keys($this->guardedTables)] as $table) {
                DB::unprepared("DROP TRIGGER IF EXISTS `{$table}_write_once_update`");
                DB::unprepared("DROP TRIGGER IF EXISTS `{$table}_write_once_delete`");
            }
        }

        Schema::dropIfExists('financial_status_logs');
    }

    private function createTrigger(string $table, string $event, string $body): void
    {
        $name = "{$table}_write_once_{$event}";
        $timing = strtoupper($event);

        DB::unprepared("DROP TRIGGER IF EXISTS `{$name}`");

        try {
            DB::unprepared("CREATE TRIGGER `{$name}` BEFORE {$timing} ON `{$table}` FOR EACH ROW BEGIN {$body} END");
        } catch (QueryException $exception) {
            // Managed MySQL with binary logging may refuse trigger creation
            // (1419/1227/1142). The model guards still apply.
            if (! in_array((int) ($exception->errorInfo[1] ?? 0), [1419, 1227, 1142], true)) {
                throw $exception;
            }

            Log::warning("Write-once trigger {$name} was not created: {$exception->getMessage()}");
        }
    }
};
