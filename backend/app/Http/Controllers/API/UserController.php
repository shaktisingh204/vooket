<?php

namespace App\Http\Controllers\API;

use App\Exceptions\AccountDeletionBlockedException;
use App\Models\Order;
use App\Models\Ride;
use App\Models\SavedPlace;
use App\Models\User;
use App\Notifications\EmailChangeVerificationNotification;
use App\Services\AccountDeletionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Validator;

class UserController extends BaseController
{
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

            // A new email is never applied directly: it stays pending until the
            // emailed code is confirmed, so an unproven address can never be
            // used to link a Google identity or receive account email.
            if (array_key_exists('email', $data)) {
                $newEmail = strtolower(trim((string) $data['email']));
                unset($data['email']);

                if ($newEmail !== strtolower((string) $user->email)) {
                    $this->startEmailChange($user, $newEmail);
                    $emailVerificationRequired = true;
                }
            }

            $user->update($data);

            $fresh = $user->fresh();

            return $this->success(
                array_merge($fresh->toArray(), [
                    'email_verification_required' => $emailVerificationRequired,
                    'pending_email' => $fresh->pending_email,
                ]),
                $emailVerificationRequired
                    ? 'Profile updated. Enter the code sent to your new email to confirm it.'
                    : 'Profile updated'
            );
        } catch (\Exception $e) {
            return $this->serverError($e);
        }
    }

    private function startEmailChange(User $user, string $newEmail): void
    {
        $code = (string) random_int(100000, 999999);
        $ttl = (int) config('auth.email_change.code_ttl_minutes', 30);

        $user->forceFill([
            'pending_email' => $newEmail,
            'pending_email_code' => Hash::make($code),
            'pending_email_expires_at' => now()->addMinutes($ttl),
        ])->save();

        Notification::route('mail', $newEmail)->notify(new EmailChangeVerificationNotification($code, $ttl));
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
            $user->forceFill([
                'email' => $user->pending_email,
                'email_verified_at' => now(),
                'pending_email' => null,
                'pending_email_code' => null,
                'pending_email_expires_at' => null,
            ])->save();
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
            $user->update(['avatar' => $path]);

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
