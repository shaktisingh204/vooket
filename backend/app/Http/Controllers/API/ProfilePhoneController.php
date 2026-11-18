<?php

namespace App\Http\Controllers\API;

use App\Exceptions\OtpCooldownException;
use App\Models\OtpCode;
use App\Models\User;
use App\Services\AuthService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Change of the signed-in user's mobile number, proven by an OTP sent to the
 * new number. The number is only written once the OTP for that exact number
 * (purpose `verify`, which the login OTP endpoint never accepts) has been verified, so a typo or someone else's
 * number can never be attached to an account.
 */
class ProfilePhoneController extends BaseController
{
    private const PURPOSE = 'verify';

    public function __construct(private readonly AuthService $authService) {}

    /**
     * POST /profile/phone/otp {phone, country_code?} -> {token, expires_at}
     */
    public function sendOtp(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'phone' => 'required|digits_between:7,15',
            'country_code' => 'sometimes|string|max:5',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $user = $request->user();
        $phone = (string) $request->input('phone');

        if ($phone === (string) $user->phone) {
            return $this->error('This is already your mobile number.', ['phone' => ['This is already your mobile number.']], 422);
        }

        if ($this->phoneTaken($phone, $user->id)) {
            return $this->error('This mobile number is already in use.', ['phone' => ['This mobile number is already in use.']], 422);
        }

        try {
            $result = $this->authService->sendOtp($phone, (string) $request->input('country_code', '+91'), self::PURPOSE);

            return $this->success($result, 'OTP sent successfully');
        } catch (OtpCooldownException $e) {
            return $this->error($e->getMessage(), null, 429);
        } catch (\Exception $e) {
            return $this->serverError($e);
        }
    }

    /**
     * POST /profile/phone {phone, country_code?, otp, token} -> updated user
     */
    public function update(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'phone' => 'required|digits_between:7,15',
            'country_code' => 'sometimes|string|max:5',
            'otp' => 'required|digits:6',
            'token' => 'required|string',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $user = $request->user();
        $phone = (string) $request->input('phone');
        $countryCode = $this->normaliseCountryCode((string) $request->input('country_code', '+91'));
        $maxAttempts = (int) config('auth.otp.max_attempts', 5);
        $failure = null;

        DB::transaction(function () use ($user, $phone, $countryCode, $request, $maxAttempts, &$failure) {
            $record = OtpCode::lockForUpdate()
                ->where('phone', $phone)
                ->where('token', (string) $request->input('token'))
                ->where('purpose', self::PURPOSE)
                ->where('expires_at', '>', now())
                ->whereNull('used_at')
                ->first();

            if (! $record) {
                $failure = 'Invalid or expired OTP';

                return;
            }

            if ($record->attempts >= $maxAttempts) {
                $record->delete();
                $failure = 'Invalid or expired OTP';

                return;
            }

            if (! password_verify((string) $request->input('otp'), (string) $record->otp)) {
                $record->increment('attempts');

                if ($record->attempts >= $maxAttempts) {
                    $record->delete();
                    $failure = 'Too many attempts. Please request a new OTP.';
                } else {
                    $failure = 'Invalid OTP';
                }

                return;
            }

            if ($this->phoneTaken($phone, $user->id)) {
                $failure = 'This mobile number is already in use.';

                return;
            }

            $record->update(['attempts' => $record->attempts + 1, 'used_at' => now()]);

            $user->forceFill([
                'phone' => $phone,
                'country_code' => $countryCode,
                'phone_verified_at' => now(),
            ])->save();
        });

        if ($failure) {
            return $this->error($failure, ['otp' => [$failure]], 422);
        }

        return $this->success($user->fresh(), 'Mobile number updated');
    }

    private function phoneTaken(string $phone, int $exceptUserId): bool
    {
        return User::withTrashed()
            ->where('phone', $phone)
            ->where('id', '!=', $exceptUserId)
            ->exists();
    }

    private function normaliseCountryCode(string $code): string
    {
        $digits = preg_replace('/\D+/', '', $code) ?: '91';

        return '+'.$digits;
    }
}
