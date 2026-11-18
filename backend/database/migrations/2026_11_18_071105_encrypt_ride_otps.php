<?php

use App\Casts\EncryptedOtp;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The trip-start OTP is now encrypted at rest (Ride's EncryptedOtp cast).
     * Widen the column to hold the encrypter payload and encrypt the codes
     * earlier releases stored in plaintext.
     */
    public function up(): void
    {
        Schema::table('rides', function (Blueprint $table) {
            $table->text('otp')->nullable()->change();
        });

        DB::table('rides')
            ->whereNotNull('otp')
            ->where('otp', '!=', '')
            ->orderBy('id')
            ->chunkById(500, function ($rows): void {
                foreach ($rows as $row) {
                    $otp = (string) $row->otp;

                    if (EncryptedOtp::isEncryptedPayload($otp)) {
                        continue;
                    }

                    DB::table('rides')->where('id', $row->id)->update(['otp' => Crypt::encryptString($otp)]);
                }
            });
    }

    /**
     * Decrypt the codes back to plaintext so code without the EncryptedOtp
     * cast can still compare a driver's input against them. A payload that
     * can no longer be decrypted (rotated APP_KEY) is cleared: the ride then
     * has no start OTP rather than an unusable one. The column stays text.
     */
    public function down(): void
    {
        DB::table('rides')
            ->whereNotNull('otp')
            ->where('otp', '!=', '')
            ->orderBy('id')
            ->chunkById(500, function ($rows): void {
                foreach ($rows as $row) {
                    $otp = (string) $row->otp;

                    if (! EncryptedOtp::isEncryptedPayload($otp)) {
                        continue;
                    }

                    try {
                        $plain = Crypt::decryptString($otp);
                    } catch (DecryptException) {
                        $plain = null;
                    }

                    DB::table('rides')->where('id', $row->id)->update(['otp' => $plain]);
                }
            });
    }
};
