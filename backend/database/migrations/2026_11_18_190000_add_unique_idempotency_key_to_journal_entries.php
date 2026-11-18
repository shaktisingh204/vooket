<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the journal idempotency key unique. Existing duplicates are kept
     * (financial records are never deleted): every duplicate after the first
     * posting gets its key suffixed with its own id so the index can be built.
     */
    public function up(): void
    {
        $duplicateKeys = DB::table('journal_entries')
            ->select('idempotency_key')
            ->whereNotNull('idempotency_key')
            ->groupBy('idempotency_key')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('idempotency_key');

        foreach ($duplicateKeys as $key) {
            $ids = DB::table('journal_entries')
                ->where('idempotency_key', $key)
                ->orderBy('id')
                ->pluck('id');

            foreach ($ids->slice(1) as $id) {
                DB::table('journal_entries')
                    ->where('id', $id)
                    ->update(['idempotency_key' => $key.'#dup'.$id]);
            }
        }

        Schema::table('journal_entries', function (Blueprint $table) {
            $table->unique('idempotency_key', 'journal_entries_idempotency_key_unique');
        });
    }

    public function down(): void
    {
        Schema::table('journal_entries', function (Blueprint $table) {
            $table->dropUnique('journal_entries_idempotency_key_unique');
        });
    }
};
