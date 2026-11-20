<?php

namespace App\Http\Controllers\API\Admin;

use App\Exceptions\AccountCredentialException;
use App\Http\Controllers\API\BaseController;
use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Services\AccountCredentialService;
use Illuminate\Http\JsonResponse;

/**
 * Admin password actions for riders (ride drivers) and delivery partners.
 * The current password is never readable; the admin can only send the
 * account a reset link or issue a temporary password (shown once).
 */
class PartnerCredentialController extends BaseController
{
    public function __construct(private AccountCredentialService $credentials) {}

    public function driverResetLink(int $id): JsonResponse
    {
        $driver = Driver::with('user')->find($id);

        return $driver ? $this->sendResetLink($driver) : $this->error('Driver not found', null, 404);
    }

    public function driverTemporaryPassword(int $id): JsonResponse
    {
        $driver = Driver::with('user')->find($id);

        return $driver ? $this->issueTemporaryPassword($driver) : $this->error('Driver not found', null, 404);
    }

    public function deliveryPartnerResetLink(int $id): JsonResponse
    {
        $partner = DeliveryPartner::with('user')->find($id);

        return $partner ? $this->sendResetLink($partner) : $this->error('Delivery partner not found', null, 404);
    }

    public function deliveryPartnerTemporaryPassword(int $id): JsonResponse
    {
        $partner = DeliveryPartner::with('user')->find($id);

        return $partner ? $this->issueTemporaryPassword($partner) : $this->error('Delivery partner not found', null, 404);
    }

    private function sendResetLink(Driver|DeliveryPartner $partner): JsonResponse
    {
        if (! $partner->user) {
            return $this->error('This account no longer exists.', null, 422);
        }

        try {
            $this->credentials->sendResetLink($partner->user, $partner::class, $partner->id);
        } catch (AccountCredentialException $e) {
            return $this->error($e->getMessage(), null, $e->status());
        }

        return $this->success(['email' => $partner->user->email], 'Password reset link sent to '.$partner->user->email);
    }

    private function issueTemporaryPassword(Driver|DeliveryPartner $partner): JsonResponse
    {
        if (! $partner->user) {
            return $this->error('This account no longer exists.', null, 422);
        }

        try {
            $temporaryPassword = $this->credentials->setTemporaryPassword($partner->user, $partner::class, $partner->id);
        } catch (AccountCredentialException $e) {
            return $this->error($e->getMessage(), null, $e->status());
        }

        return $this->success(
            ['temporary_password' => $temporaryPassword],
            'Temporary password set. Share it with the account holder; it is not shown again.',
        )->header('Cache-Control', 'no-store');
    }
}
