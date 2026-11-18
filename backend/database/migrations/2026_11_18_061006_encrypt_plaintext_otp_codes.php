<?php

use App\Casts\EncryptedOtp;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

return new class extends Migration
{
    /**
     * Encrypt OTP codes that earlier releases stored in plaintext (delivery
     * OTPs). Hashed login OTPs and already-encrypted rows are left alone;
     * OtpCode's EncryptedOtp cast keeps every new row encrypted.
     */
    public function up(): void
    {
        DB::table('otp_codes')
            ->whereNotNull('otp')
            ->where('otp', '!=', '')
            ->orderBy('id')
            ->chunkById(500, function ($rows): void {
                foreach ($rows as $row) {
                    $otp = (string) $row->otp;

                    if (Hash::isHashed($otp) || EncryptedOtp::isEncryptedPayload($otp)) {
                        continue;
                    }

                    DB::table('otp_codes')->where('id', $row->id)->update(['otp' => Crypt::encryptString($otp)]);
                }
            });
    }

    /**
     * Encryption at rest is not reverted: decrypting codes back to plaintext
     * would reintroduce the exposure this migration removes.
     */
    public function down(): void
    {
        //
    }
};
