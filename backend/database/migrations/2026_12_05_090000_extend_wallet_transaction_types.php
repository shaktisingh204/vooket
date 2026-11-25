<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * wallet_transactions.type is a MySQL ENUM, but the app writes types the
 * enum never listed: vendor/partner penalty recovery ('PENALTY'), penalty
 * waivers ('PENALTY_REVERSAL') and customer refer & earn rewards
 * ('REFERRAL'). MySQL rejects those inserts ("Data truncated for column
 * 'type'"), so penalties, waivers and referral rewards failed in production.
 *
 * Additive and idempotent: the new definition is the union of whatever the
 * column already allows (so a value hot-fixed in by hand is kept) and every
 * type the app writes. SQLite stores the column as a plain string, so this
 * is a no-op there.
 */
return new class extends Migration
{
    /**
     * Every wallet transaction type the application writes, in the order the
     * enum has always listed them, followed by the new ones.
     */
    private const TYPES = [
        'EARNING', 'CREDIT', 'DEBIT', 'REFUND', 'COMMISSION', 'PAYOUT', 'SETTLEMENT', 'BONUS',
        'INCENTIVE', 'CASH_COLLECTION', 'ADJUSTMENT', 'REVERSAL', 'TOP_UP', 'PURCHASE', 'WITHDRAWAL',
        'PENALTY', 'PENALTY_REVERSAL', 'REFERRAL',
    ];

    public function up(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        $values = array_values(array_unique([...$this->currentValues(), ...self::TYPES]));
        $list = implode(',', array_map(fn (string $value) => DB::getPdo()->quote($value), $values));

        DB::statement("ALTER TABLE wallet_transactions MODIFY type ENUM({$list}) NOT NULL");
    }

    /**
     * Narrowing the enum back would truncate rows that already use the new
     * types, so the rollback leaves the column as it is.
     */
    public function down(): void
    {
        //
    }

    /**
     * @return list<string>
     */
    private function currentValues(): array
    {
        $column = DB::selectOne(
            'SELECT column_type FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?',
            ['wallet_transactions', 'type'],
        );

        $type = (string) ($column->column_type ?? $column->COLUMN_TYPE ?? '');

        if (! preg_match('/^enum\((.*)\)$/i', $type, $matches)) {
            return [];
        }

        preg_match_all("/'((?:[^']|'')*)'/", $matches[1], $values);

        return array_map(fn (string $value) => str_replace("''", "'", $value), $values[1]);
    }
};
