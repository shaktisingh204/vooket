<?php

use App\Support\PhoneNumber;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * - otp_codes.destination records the exact E.164 number an OTP was sent
     *   to, so it can only be redeemed for that same number and country.
     * - users.phone is canonicalised to the national number so one handset
     *   cannot hold several accounts under different spellings
     *   (9876543210 / 09876543210 / 919876543210 / 00919876543210).
     */
    public function up(): void
    {
        if (! Schema::hasColumn('otp_codes', 'destination')) {
            Schema::table('otp_codes', function (Blueprint $table) {
                $table->string('destination', 24)->nullable()->after('phone');
            });
        }

        DB::table('users')
            ->whereNotNull('phone')
            ->orderBy('id')
            ->chunkById(500, function ($users) {
                foreach ($users as $user) {
                    $canonical = PhoneNumber::national((string) $user->phone, $user->country_code ?? null);

                    if ($canonical === (string) $user->phone) {
                        continue;
                    }

                    if ($canonical === '' || DB::table('users')->where('phone', $canonical)->where('id', '!=', $user->id)->exists()) {
                        Log::warning('Phone canonicalisation skipped: duplicate or empty canonical number', ['user_id' => $user->id]);

                        continue;
                    }

                    DB::table('users')->where('id', $user->id)->update(['phone' => $canonical]);
                }
            });

        // Outstanding login/verify OTPs were not bound to a destination; they
        // expire within minutes, so invalidate them rather than trust them.
        DB::table('otp_codes')->whereNull('order_id')->whereNull('destination')->whereNull('used_at')->delete();
    }

    public function down(): void
    {
        if (Schema::hasColumn('otp_codes', 'destination')) {
            Schema::table('otp_codes', function (Blueprint $table) {
                $table->dropColumn('destination');
            });
        }
    }
};
