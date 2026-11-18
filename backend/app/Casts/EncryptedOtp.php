<?php

namespace App\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;

/**
 * Keeps OTP codes out of the database in plaintext.
 *
 * otp_codes.otp holds two kinds of value: one-way hashes for codes that are
 * only ever compared (login OTPs, written already hashed by AuthService) and
 * codes that must be read back (the delivery OTP the customer shows to the
 * partner). Hashes pass through untouched; anything else is encrypted with
 * the application key on write and decrypted on read.
 *
 * Reads tolerate legacy plaintext rows (returned as-is) and return null for
 * a payload that can no longer be decrypted (e.g. after an APP_KEY rotation
 * without APP_PREVIOUS_KEYS), so a stale row behaves like a missing code.
 */
class EncryptedOtp implements CastsAttributes
{
    /**
     * Cast the given value.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null || $value === '') {
            return $value;
        }

        $value = (string) $value;

        if (! self::isEncryptedPayload($value)) {
            return $value;
        }

        try {
            return Crypt::decryptString($value);
        } catch (DecryptException) {
            return null;
        }
    }

    /**
     * Prepare the given value for storage.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null || $value === '') {
            return $value;
        }

        $value = (string) $value;

        if (Hash::isHashed($value) || self::isEncryptedPayload($value)) {
            return $value;
        }

        return Crypt::encryptString($value);
    }

    /**
     * Whether the stored value is a Laravel encrypter payload.
     */
    public static function isEncryptedPayload(string $value): bool
    {
        $decoded = base64_decode($value, true);

        if ($decoded === false) {
            return false;
        }

        $payload = json_decode($decoded, true);

        return is_array($payload) && isset($payload['iv'], $payload['value'], $payload['mac']);
    }
}
