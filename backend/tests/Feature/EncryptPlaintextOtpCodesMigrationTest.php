<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class EncryptPlaintextOtpCodesMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_plaintext_codes_are_encrypted_and_hashed_or_encrypted_codes_are_left_alone(): void
    {
        $hashed = bcrypt('111111');
        $encrypted = Crypt::encryptString('222222');

        $plaintextId = $this->insertOtp('333333', 'delivery');
        $hashedId = $this->insertOtp($hashed, 'login');
        $encryptedId = $this->insertOtp($encrypted, 'delivery');

        $migration = require database_path('migrations/2026_11_18_061006_encrypt_plaintext_otp_codes.php');
        $migration->up();

        $migrated = DB::table('otp_codes')->where('id', $plaintextId)->value('otp');
        $this->assertNotSame('333333', $migrated);
        $this->assertSame('333333', Crypt::decryptString($migrated));
        $this->assertSame($hashed, DB::table('otp_codes')->where('id', $hashedId)->value('otp'));
        $this->assertSame($encrypted, DB::table('otp_codes')->where('id', $encryptedId)->value('otp'));
    }

    private function insertOtp(string $otp, string $purpose): int
    {
        return DB::table('otp_codes')->insertGetId([
            'phone' => '9000000999',
            'otp' => $otp,
            'purpose' => $purpose,
            'token' => bin2hex(random_bytes(16)),
            'attempts' => 0,
            'expires_at' => now()->addMinutes(10),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
