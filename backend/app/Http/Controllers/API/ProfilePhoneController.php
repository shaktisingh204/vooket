<?php

namespace App\Http\Controllers\API;

use App\Exceptions\OtpCooldownException;
use App\Models\CustomerAccountEvent;
use App\Models\OtpCode;
use App\Models\User;
use App\Services\AuthService;
use App\Services\CustomerAccountHistoryService;
use App\Support\PhoneNumber;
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
            'country_code' => PhoneNumber::countryCodeRules(),
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $user = $request->user();
        $countryCode = PhoneNumber::normaliseCountryCode((string) $request->input('country_code', ''));
        $phone = PhoneNumber::national((string) $request->input('phone'), $countryCode);

        if ($phone === (string) $user->phone && $countryCode === PhoneNumber::normaliseCountryCode($user->country_code)) {
            return $this->error('This is already your mobile number.', ['phone' => ['This is already your mobile number.']], 422);
        }

        if ($this->phoneTaken($phone, $user->id)) {
            return $this->error('This mobile number is already in use.', ['phone' => ['This mobile number is already in use.']], 422);
        }

        try {
            $result = $this->authService->sendOtp($phone, $countryCode, self::PURPOSE);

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
            'country_code' => PhoneNumber::countryCodeRules(),
            'otp' => 'required|digits:6',
            'token' => 'required|string',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $user = $request->user();
        $countryCode = PhoneNumber::normaliseCountryCode((string) $request->input('country_code', ''));
        $phone = PhoneNumber::national((string) $request->input('phone'), $countryCode);
        // The OTP must have been delivered to exactly this number and country.
        $destination = $countryCode.$phone;
        $maxAttempts = (int) config('auth.otp.max_attempts', 5);
        $failure = null;

        DB::transaction(function () use ($user, $phone, $countryCode, $destination, $request, $maxAttempts, &$failure) {
            $record = OtpCode::lockForUpdate()
                ->where('phone', $phone)
                ->where('destination', $destination)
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

            $oldPhone = CustomerAccountHistoryService::maskPhone($user->phone, $user->country_code);

            $user->forceFill([
                'phone' => $phone,
                'country_code' => $countryCode,
                'phone_verified_at' => now(),
            ])->save();

            app(CustomerAccountHistoryService::class)->recordByCustomer(
                $user,
                CustomerAccountEvent::EVENT_PHONE_CHANGED,
                'Mobile number changed by the customer (verified by OTP)',
                ['phone' => $oldPhone],
                ['phone' => CustomerAccountHistoryService::maskPhone($phone, $countryCode)],
            );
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
}
