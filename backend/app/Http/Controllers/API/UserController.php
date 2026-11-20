<?php

namespace App\Http\Controllers\API;

use App\Exceptions\AccountDeletionBlockedException;
use App\Models\CustomerAccountEvent;
use App\Models\Order;
use App\Models\Ride;
use App\Models\SavedPlace;
use App\Models\User;
use App\Notifications\EmailChangeVerificationNotification;
use App\Services\AccountDeletionService;
use App\Services\CustomerAccountHistoryService;
use App\Services\Mail\MailConfigurationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Validator;

class UserController extends BaseController
{
    /**
     * Profile fields whose before / after values are kept in the customer's
     * account history; preference blobs are recorded as "changed" only.
     */
    private const HISTORY_FIELDS = ['name', 'language', 'currency', 'timezone'];

    private const HISTORY_PREFERENCE_FIELDS = ['notification_preferences', 'privacy_settings'];

    public function __construct(private CustomerAccountHistoryService $history) {}

    public function show(Request $request)
    {
        $user = $request->user()->load(['addresses', 'wallet' => fn ($q) => $q->where('wallet_type', 'customer')]);

        return $this->success($user);
    }

    public function update(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'name' => 'sometimes|string|max:255',
            'email' => 'sometimes|email|unique:users,email,'.$request->user()->id,
            'language' => 'sometimes|string|max:10',
            // §11.3 single currency: INR is the only accepted value.
            'currency' => 'sometimes|string|in:INR',
            'timezone' => 'sometimes|string|max:50',
            'notification_preferences' => 'sometimes|array',
            'privacy_settings' => 'sometimes|array',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        try {
            $user = $request->user();
            $data = $validator->validated();
            $emailVerificationRequired = false;
            $emailDeliveryFailed = false;

            // A new email is never applied directly: it stays pending until the
            // emailed code is confirmed, so an unproven address can never be
            // used to link a Google identity or receive account email.
            if (array_key_exists('email', $data)) {
                $newEmail = strtolower(trim((string) $data['email']));
                unset($data['email']);

                if ($newEmail !== strtolower((string) $user->email)) {
                    $emailVerificationRequired = $this->startEmailChange($user, $newEmail);
                    $emailDeliveryFailed = ! $emailVerificationRequired;
                }
            }

            $before = $user->only(array_merge(self::HISTORY_FIELDS, self::HISTORY_PREFERENCE_FIELDS));

            DB::transaction(function () use ($user, $data, $before, $emailVerificationRequired) {
                $user->update($data);
                $this->recordProfileChange($user, $before, $emailVerificationRequired);
            });

            $fresh = $user->fresh();

            return $this->success(
                array_merge($fresh->toArray(), [
                    'email_verification_required' => $emailVerificationRequired,
                    'email_delivery_failed' => $emailDeliveryFailed,
                    'pending_email' => $fresh->pending_email,
                ]),
                match (true) {
                    $emailVerificationRequired => 'Profile updated. Enter the code sent to your new email to confirm it.',
                    $emailDeliveryFailed => 'Profile updated, but we could not send a verification code to that email right now. Your email was not changed; please try again later.',
                    default => 'Profile updated',
                }
            );
        } catch (\Exception $e) {
            return $this->serverError($e);
        }
    }

    /**
     * Customer account history for a self-service profile edit (admin
     * "History" tab). Nothing is written when nothing changed.
     *
     * @param  array<string, mixed>  $before
     */
    private function recordProfileChange(User $user, array $before, bool $emailChangeStarted): void
    {
        $old = [];
        $new = [];

        foreach (self::HISTORY_FIELDS as $field) {
            if ((string) ($before[$field] ?? '') !== (string) ($user->{$field} ?? '')) {
                $old[$field] = $before[$field] ?? null;
                $new[$field] = $user->{$field};
            }
        }

        $preferences = array_values(array_filter(
            self::HISTORY_PREFERENCE_FIELDS,
            fn (string $field) => json_encode($before[$field] ?? null) !== json_encode($user->{$field} ?? null),
        ));

        if ($old === [] && $preferences === [] && ! $emailChangeStarted) {
            return;
        }

        $this->history->recordByCustomer(
            $user,
            CustomerAccountEvent::EVENT_PROFILE_UPDATED,
            'Profile updated by the customer in the app',
            $old,
            $new,
            array_filter([
                'preferences_changed' => $preferences ?: null,
                'email_change_requested' => $emailChangeStarted ? CustomerAccountHistoryService::maskEmail($user->pending_email) : null,
            ]),
        );
    }

    /**
     * Park the new email as pending and send its confirmation code. Returns
     * false, with nothing left pending, when the code could not be sent (no
     * mail provider configured or the provider failing), so the rest of the
     * profile update still saves and the customer is told the email did not
     * change instead of waiting for a code that never arrives.
     */
    private function startEmailChange(User $user, string $newEmail): bool
    {
        $code = (string) random_int(100000, 999999);
        $ttl = (int) config('auth.email_change.code_ttl_minutes', 30);

        $user->forceFill([
            'pending_email' => $newEmail,
            'pending_email_code' => Hash::make($code),
            'pending_email_expires_at' => now()->addMinutes($ttl),
        ])->save();

        try {
            $this->sendEmailChangeCode($newEmail, new EmailChangeVerificationNotification($code, $ttl));
        } catch (\Throwable $e) {
            report($e);

            $user->forceFill([
                'pending_email' => null,
                'pending_email_code' => null,
                'pending_email_expires_at' => null,
            ])->save();

            return false;
        }

        return true;
    }

    /**
     * Deliver the email-change code on the transport that really sends mail:
     * the admin-configured SMTP (Admin -> Integrations -> SMTP / Email), the
     * same transport password resets use. Without it, a production server
     * whose default mailer only logs or buffers mail cannot deliver the code,
     * so that is reported as a failure instead of a code nobody receives.
     *
     * @throws \RuntimeException when no transport can deliver the code
     */
    private function sendEmailChangeCode(string $email, EmailChangeVerificationNotification $notification): void
    {
        $mail = app(MailConfigurationService::class);

        if ($mail->isConfigured()) {
            $mail->withSmtpMailer(fn () => Notification::route('mail', $email)->notifyNow($notification));

            return;
        }

        if (app()->isProduction() && in_array(config('mail.default'), ['log', 'array'], true)) {
            throw new \RuntimeException('No email provider is configured.');
        }

        Notification::route('mail', $email)->notify($notification);
    }

    /**
     * Confirm a pending email change with the emailed code.
     */
    public function verifyEmailChange(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'code' => 'required|digits:6',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $user = $request->user();
        $invalid = 'This code is invalid or has expired.';

        if (! $user->pending_email
            || ! $user->pending_email_code
            || ! $user->pending_email_expires_at
            || $user->pending_email_expires_at->isPast()
            || ! Hash::check((string) $request->input('code'), $user->pending_email_code)) {
            return $this->error($invalid, null, 422);
        }

        $taken = User::withTrashed()
            ->where('email', $user->pending_email)
            ->where('id', '!=', $user->id)
            ->exists();

        if ($taken) {
            $user->forceFill(['pending_email' => null, 'pending_email_code' => null, 'pending_email_expires_at' => null])->save();

            return $this->error('This email address is already in use.', null, 422);
        }

        DB::transaction(function () use ($user) {
            $oldEmail = $user->email;

            $user->forceFill([
                'email' => $user->pending_email,
                'email_verified_at' => now(),
                'pending_email' => null,
                'pending_email_code' => null,
                'pending_email_expires_at' => null,
            ])->save();

            $this->history->recordByCustomer(
                $user,
                CustomerAccountEvent::EVENT_EMAIL_CHANGED,
                'Email changed by the customer (confirmed with the emailed code)',
                ['email' => CustomerAccountHistoryService::maskEmail($oldEmail)],
                ['email' => CustomerAccountHistoryService::maskEmail($user->email)],
            );
        });

        return $this->success($user->fresh(), 'Email updated');
    }

    public function uploadAvatar(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'avatar' => 'required|image|mimes:jpeg,png,webp|max:2048',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        try {
            $user = $request->user();
            $path = $request->file('avatar')->store('avatars', 'public');
            $hadAvatar = ! empty($user->getRawOriginal('avatar'));
            $user->update(['avatar' => $path]);

            $this->history->recordByCustomer(
                $user,
                CustomerAccountEvent::EVENT_AVATAR_CHANGED,
                $hadAvatar ? 'Profile photo replaced by the customer' : 'Profile photo added by the customer',
            );

            return $this->success(['avatar' => $user->fresh()->avatar], 'Avatar uploaded');
        } catch (\Exception $e) {
            return $this->serverError($e);
        }
    }

    /**
     * C1: delete the account. Personal data is anonymised and every token is
     * revoked; orders, rides, payments and wallet history are retained.
     */
    public function destroy(Request $request, AccountDeletionService $deletion)
    {
        $validator = Validator::make($request->all(), [
            'reason' => 'sometimes|nullable|string|max:500',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        try {
            $deletion->delete($request->user(), $request->input('reason'));

            return $this->success(null, 'Your account has been deleted');
        } catch (AccountDeletionBlockedException $e) {
            return $this->error($e->getMessage(), ['reason_code' => $e->reasonCode()], 409);
        } catch (\Exception $e) {
            return $this->serverError($e);
        }
    }

    public function activity(Request $request)
    {
        $user = $request->user();

        $orders = Order::where('user_id', $user->id)
            ->latest()
            ->limit(20)
            ->get(['id', 'order_number', 'status', 'total_amount', 'order_type', 'created_at']);

        $rides = Ride::where('user_id', $user->id)
            ->latest()
            ->limit(20)
            ->get(['id', 'ride_number', 'status', 'estimated_fare', 'created_at']);

        return $this->success([
            'food' => $orders->where('order_type', 'food')->values(),
            'grocery' => $orders->where('order_type', 'grocery')->values(),
            'rides' => $rides,
        ]);
    }

    public function savedPlaces(Request $request)
    {
        $places = SavedPlace::where('user_id', $request->user()->id)->get();

        return $this->success($places);
    }

    public function storeSavedPlace(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'label' => 'required|string|max:50',
            'address' => 'required|string|max:255',
            'latitude' => 'required|numeric',
            'longitude' => 'required|numeric',
            'icon' => 'sometimes|string|max:50',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        try {
            $place = SavedPlace::create(array_merge(
                $validator->validated(),
                ['user_id' => $request->user()->id]
            ));

            return $this->success($place, 'Place saved', 201);
        } catch (\Exception $e) {
            return $this->serverError($e);
        }
    }

    public function destroySavedPlace(Request $request, SavedPlace $savedPlace)
    {
        if ($savedPlace->user_id !== $request->user()->id) {
            return $this->error('Saved place not found', null, 404);
        }

        $savedPlace->delete();

        return $this->success(null, 'Place removed');
    }
}
