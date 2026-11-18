<?php

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Encrypts Aadhaar, PAN, bank account and IFSC values at rest.
 *
 * The models read these columns through Laravel's `encrypted` cast, so the
 * columns are widened to TEXT (a ciphertext is far longer than 255 chars)
 * and every existing plaintext value is encrypted in place. Values that
 * already decrypt with the application key are skipped, so the migration is
 * safe to re-run.
 */
return new class extends Migration
{
    /**
     * @var array<string, list<string>>
     */
    private array $columns = [
        'drivers' => ['aadhar_number', 'pan_number', 'bank_account_number', 'bank_ifsc'],
        'delivery_partners' => ['aadhar_number', 'bank_account_number', 'bank_ifsc'],
        'vendors' => ['pan_number', 'bank_account_number', 'bank_ifsc'],
        'payouts' => ['bank_account_number', 'bank_ifsc'],
    ];

    public function up(): void
    {
        foreach ($this->columns as $table => $columns) {
            Schema::table($table, function (Blueprint $blueprint) use ($columns) {
                foreach ($columns as $column) {
                    $blueprint->text($column)->nullable()->change();
                }
            });

            $this->rewrite($table, $columns, function (string $value): ?string {
                return $this->isEncrypted($value) ? null : Crypt::encryptString($value);
            });
        }
    }

    public function down(): void
    {
        foreach ($this->columns as $table => $columns) {
            $this->rewrite($table, $columns, function (string $value): ?string {
                return $this->isEncrypted($value) ? Crypt::decryptString($value) : null;
            });

            Schema::table($table, function (Blueprint $blueprint) use ($columns) {
                foreach ($columns as $column) {
                    $blueprint->string($column)->nullable()->change();
                }
            });
        }
    }

    /**
     * Apply $transform to every non-empty value of the given columns. A null
     * result from $transform leaves that value untouched.
     *
     * @param  list<string>  $columns
     * @param  callable(string): ?string  $transform
     */
    private function rewrite(string $table, array $columns, callable $transform): void
    {
        DB::table($table)
            ->select(array_merge(['id'], $columns))
            ->orderBy('id')
            ->chunkById(500, function ($rows) use ($table, $columns, $transform): void {
                foreach ($rows as $row) {
                    $updates = [];

                    foreach ($columns as $column) {
                        $value = $row->{$column};

                        if ($value === null || $value === '') {
                            continue;
                        }

                        $transformed = $transform((string) $value);

                        if ($transformed !== null) {
                            $updates[$column] = $transformed;
                        }
                    }

                    if ($updates !== []) {
                        DB::table($table)->where('id', $row->id)->update($updates);
                    }
                }
            });
    }

    private function isEncrypted(string $value): bool
    {
        try {
            Crypt::decryptString($value);

            return true;
        } catch (DecryptException) {
            return false;
        }
    }
};
