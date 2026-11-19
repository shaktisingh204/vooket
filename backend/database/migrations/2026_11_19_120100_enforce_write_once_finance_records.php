<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Database-level write-once enforcement for financial and audit records.
 *
 * The models already refuse edits and deletes (WriteOnceRecord) and bulk
 * query-builder writes (WriteOnceBuilder). These MySQL/MariaDB triggers stop
 * the same edits when they come from raw SQL, a console session or another
 * client. Corrections are booked as new rows (reversing journal entries,
 * wallet adjustments, commission reversals).
 *
 * - Fully immutable tables refuse every UPDATE and DELETE.
 * - Lifecycle tables refuse DELETE and any change to a recorded column; only
 *   the listed lifecycle columns may move, under the stated condition.
 *
 * TRUNCATE (finance:reset) and foreign-key cascades do not fire triggers, so
 * they keep working. SQLite (the test database) is skipped; the model guards
 * are exercised there instead. A migration that must repair one of these
 * tables has to drop the trigger first and recreate it afterwards.
 */
return new class extends Migration
{
    /**
     * @var list<string>
     */
    private array $immutableTables = [
        'journal_entries',
        'journal_lines',
        'ledger_entries',
        'financial_adjustments',
        'commission_reversals',
        'audit_logs',
    ];

    /**
     * table => [lifecycle columns, extra SQL condition that must hold on update]
     *
     * @var array<string, array{0: list<string>, 1: string|null}>
     */
    private array $lifecycleTables = [
        'wallet_transactions' => [
            ['status', 'reversed_at', 'meta', 'updated_at'],
            "OLD.status = 'pending' AND NEW.status IN ('completed', 'reversed', 'failed')",
        ],
        'commissions' => [
            ['status', 'updated_at'],
            "LOWER(OLD.status) <> 'reversed'",
        ],
        'driver_earnings' => [
            ['status', 'meta', 'updated_at'],
            null,
        ],
        'delivery_partner_earnings' => [
            ['status', 'payout_id', 'paid_at', 'meta', 'updated_at'],
            null,
        ],
    ];

    public function up(): void
    {
        if (! $this->supportsTriggers()) {
            return;
        }

        foreach ($this->immutableTables as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $this->createTrigger($table, 'update', "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$table} rows are write-once; post a correcting entry';");
            $this->createDeleteTrigger($table);
        }

        foreach ($this->lifecycleTables as $table => [$lifecycleColumns, $condition]) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $frozen = array_values(array_diff(Schema::getColumnListing($table), $lifecycleColumns));
            $changed = implode(' OR ', array_map(fn (string $column) => "NOT (OLD.`{$column}` <=> NEW.`{$column}`)", $frozen));

            $body = "IF {$changed} THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$table}: recorded amounts are write-once'; END IF;";

            if ($condition !== null) {
                $body .= " IF NOT ({$condition}) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$table}: lifecycle transition not allowed'; END IF;";
            }

            $this->createTrigger($table, 'update', $body);
            $this->createDeleteTrigger($table);
        }
    }

    public function down(): void
    {
        if (! $this->supportsTriggers()) {
            return;
        }

        foreach ([...$this->immutableTables, ...array_keys($this->lifecycleTables)] as $table) {
            DB::unprepared("DROP TRIGGER IF EXISTS `{$table}_write_once_update`");
            DB::unprepared("DROP TRIGGER IF EXISTS `{$table}_write_once_delete`");
        }
    }

    private function supportsTriggers(): bool
    {
        return in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
    }

    private function createDeleteTrigger(string $table): void
    {
        $this->createTrigger($table, 'delete', "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$table} rows cannot be deleted; post a correcting entry';");
    }

    private function createTrigger(string $table, string $event, string $body): void
    {
        $name = "{$table}_write_once_{$event}";
        $timing = strtoupper($event);

        DB::unprepared("DROP TRIGGER IF EXISTS `{$name}`");

        try {
            DB::unprepared("CREATE TRIGGER `{$name}` BEFORE {$timing} ON `{$table}` FOR EACH ROW BEGIN {$body} END");
        } catch (QueryException $exception) {
            // 1419/1227/1142: the database user may not create triggers while
            // binary logging is on (managed MySQL without
            // log_bin_trust_function_creators). The model guards still apply;
            // the deploy log says the DB-level guard is missing.
            $code = (int) ($exception->errorInfo[1] ?? 0);

            if (! in_array($code, [1419, 1227, 1142], true)) {
                throw $exception;
            }

            Log::warning("Write-once trigger {$name} was not created: {$exception->getMessage()}");
        }
    }
};
