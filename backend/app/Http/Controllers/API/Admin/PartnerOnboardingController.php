<?php

namespace App\Http\Controllers\API\Admin;

use App\Exceptions\AccountAlreadyExistsException;
use App\Exceptions\VehicleRegistrationConflictException;
use App\Http\Controllers\API\BaseController;
use App\Http\Middleware\EnsureAdminAccess;
use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Models\Role;
use App\Models\User;
use App\Models\VehicleDocument;
use App\Models\Vendor;
use App\Models\VendorDocument;
use App\Services\AuditService;
use App\Services\AuthService;
use App\Services\DriverVehicleService;
use App\Services\KycDocumentService;
use App\Services\WalletService;
use App\Support\PhoneNumber;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Admin onboarding of delivery partners and ride drivers, plus per-document
 * KYC review for drivers, delivery partners and vendors.
 *
 * An admin-onboarded account is created with the same user, role, wallets
 * and profile rows as self-registration (no phone OTP: the admin vouches for
 * the person), optionally approved straight away, with KYC documents
 * uploaded to the private disk through {@see KycDocumentService}.
 */
class PartnerOnboardingController extends BaseController
{
    /**
     * @var list<string>
     */
    public const DOCUMENT_TYPES = ['license', 'insurance', 'rc', 'profile_photo', 'aadhar'];

    public function __construct(
        private WalletService $walletService,
        private KycDocumentService $kycDocuments,
        private AuditService $audit,
    ) {}

    public function storeDeliveryPartner(Request $request): JsonResponse
    {
        return $this->onboard($request, 'delivery_partner');
    }

    public function storeDriver(Request $request): JsonResponse
    {
        return $this->onboard($request, 'driver');
    }

    public function uploadDeliveryPartnerDocuments(Request $request, int $id): JsonResponse
    {
        $partner = DeliveryPartner::find($id);
        if (! $partner) {
            return $this->error('Delivery partner not found', null, 404);
        }

        return $this->uploadFor($request, $partner);
    }

    public function uploadDriverDocuments(Request $request, int $id): JsonResponse
    {
        $driver = Driver::find($id);
        if (! $driver) {
            return $this->error('Driver not found', null, 404);
        }

        return $this->uploadFor($request, $driver);
    }

    public function reviewDeliveryPartnerDocument(Request $request, int $id, int $document): JsonResponse
    {
        $partner = DeliveryPartner::find($id);
        if (! $partner) {
            return $this->error('Delivery partner not found', null, 404);
        }

        $data = $this->validateReview($request);
        if ($data instanceof JsonResponse) {
            return $data;
        }

        // The documents live in one JSON column the partner app also appends
        // to, so read-modify-write under a row lock to never drop an upload.
        $old = DB::transaction(function () use ($partner, $document, $data, $request): ?string {
            $locked = DeliveryPartner::whereKey($partner->id)->lockForUpdate()->first();
            $documents = array_values((array) ($locked?->documents ?? []));

            if (! isset($documents[$document]) || ! is_array($documents[$document])) {
                return null;
            }

            $previous = (string) ($documents[$document]['status'] ?? 'pending');
            $documents[$document] = array_merge($documents[$document], [
                'status' => $data['status'],
                'rejection_reason' => $data['status'] === 'rejected' ? $data['rejection_reason'] : null,
                'reviewed_at' => now()->toIso8601String(),
                'reviewed_by' => $request->user()->id,
            ]);
            $locked->update(['documents' => $documents]);

            return $previous;
        });

        if ($old === null) {
            return $this->error('Document not found', null, 404);
        }

        $this->logReview($request, $partner, $document, (string) $old, $data);

        return $this->success($this->presentPartnerDocuments($partner->fresh()), 'Document '.$data['status']);
    }

    public function reviewDriverDocument(Request $request, int $id, int $document): JsonResponse
    {
        $driver = Driver::with('vehicles:id,driver_id')->find($id);
        if (! $driver) {
            return $this->error('Driver not found', null, 404);
        }

        $data = $this->validateReview($request);
        if ($data instanceof JsonResponse) {
            return $data;
        }

        $record = VehicleDocument::whereKey($document)
            ->where(fn ($q) => $q->where('driver_id', $driver->id)->orWhereIn('vehicle_id', $driver->vehicles->pluck('id')))
            ->first();

        if (! $record) {
            return $this->error('Document not found', null, 404);
        }

        $old = $record->status;
        $record->update([
            'status' => $data['status'],
            'rejection_reason' => $data['status'] === 'rejected' ? $data['rejection_reason'] : null,
            'reviewed_at' => now(),
            'reviewed_by' => $request->user()->id,
        ]);

        $this->logReview($request, $driver, $record->id, (string) $old, $data);

        return $this->success($record->fresh(), 'Document '.$data['status']);
    }

    public function reviewVendorDocument(Request $request, int $id, int $document): JsonResponse
    {
        $vendor = Vendor::find($id);
        if (! $vendor) {
            return $this->error('Vendor not found', null, 404);
        }

        $data = $this->validateReview($request);
        if ($data instanceof JsonResponse) {
            return $data;
        }

        $record = VendorDocument::where('vendor_id', $vendor->id)->find($document);
        if (! $record) {
            return $this->error('Document not found', null, 404);
        }

        $old = $record->status;
        $record->update([
            'status' => $data['status'],
            'rejection_reason' => $data['status'] === 'rejected' ? $data['rejection_reason'] : null,
            'reviewed_at' => now(),
            'reviewed_by' => $request->user()->id,
        ]);

        $this->logReview($request, $vendor, $record->id, (string) $old, $data);

        return $this->success($record->fresh(), 'Document '.$data['status']);
    }

    private function onboard(Request $request, string $role): JsonResponse
    {
        $validator = Validator::make($request->all(), array_merge([
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255',
            'phone' => 'required|digits_between:7,15',
            'country_code' => PhoneNumber::countryCodeRules(),
            'password' => 'required|string|min:8|max:255',
            'approve' => 'sometimes|boolean',
            'vehicle_number' => 'required|string|max:20',
            'vehicle_model' => 'sometimes|nullable|string|max:100',
            'vehicle_color' => 'sometimes|nullable|string|max:50',
            'license_number' => 'required|string|max:50',
            'license_expiry' => 'required|date|after:today',
            'aadhar_number' => 'required|string|max:20',
            'bank_account_name' => 'sometimes|nullable|string|max:255',
            'bank_account_number' => 'sometimes|nullable|string|max:40',
            'bank_ifsc' => 'sometimes|nullable|string|max:20',
            'bank_name' => 'sometimes|nullable|string|max:100',
            'documents' => 'sometimes|array|max:10',
        ], $role === 'driver' ? [
            'vehicle_type_id' => 'required|integer|exists:vehicle_types,id',
            'pan_number' => 'sometimes|nullable|string|max:20',
        ] : [
            'vehicle_type' => 'required|in:car,bike,scooter,bicycle',
            'service_types' => 'required|array|min:1',
            'service_types.*' => 'in:food,grocery',
            'zone_id' => 'required|integer|exists:zones,id',
        ], $request->has('documents') ? $this->kycDocuments->uploadRules(self::DOCUMENT_TYPES) : []));

        if ($request->has('documents')) {
            $this->kycDocuments->rejectNonImagePublicDocuments($validator);
        }

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $data = $validator->validated();
        $data['country_code'] = PhoneNumber::normaliseCountryCode($data['country_code'] ?? null);
        $data['phone'] = PhoneNumber::national($data['phone'], $data['country_code']);
        $approve = (bool) ($data['approve'] ?? true);

        // Creating an account only needs the create right; approving it on the
        // spot is the same decision as the approve/update review flow.
        if ($approve && ! $this->canApprove($request->user(), $role)) {
            return $this->error('You do not have permission to approve this account. Leave it pending review.', null, 403);
        }

        try {
            AuthService::assertCredentialsAvailable($data['phone'], $data['email'], $data['country_code']);
        } catch (AccountAlreadyExistsException $e) {
            return $this->error('Validation failed', ['phone' => [$e->getMessage()]], 422);
        }

        $storedFiles = [];

        try {
            $profile = DB::transaction(function () use ($data, $role, $approve, $request, &$storedFiles) {
                $user = User::create([
                    'name' => $data['name'],
                    'email' => $data['email'],
                    'phone' => $data['phone'],
                    'country_code' => $data['country_code'],
                    'password' => $data['password'],
                    'referral_code' => $this->referralCode(),
                    'user_type' => $role,
                    'is_active' => true,
                    'is_verified' => true,
                ]);

                $roleModel = Role::firstOrCreate(['slug' => $role], ['name' => Str::headline($role), 'is_system' => true]);
                $user->roles()->syncWithoutDetaching([$roleModel->id]);

                $this->walletService->ensureWallet($user, $role);
                $this->walletService->ensureWallet($user, 'platform');

                $fields = [
                    'user_id' => $user->id,
                    'status' => $approve ? 'approved' : 'pending',
                    'reviewed_at' => $approve ? now() : null,
                    'vehicle_number' => $data['vehicle_number'],
                    'vehicle_model' => $data['vehicle_model'] ?? null,
                    'vehicle_color' => $data['vehicle_color'] ?? null,
                    'license_number' => $data['license_number'],
                    'license_expiry' => $data['license_expiry'],
                    'aadhar_number' => $data['aadhar_number'],
                    'bank_account_name' => $data['bank_account_name'] ?? null,
                    'bank_account_number' => $data['bank_account_number'] ?? null,
                    'bank_ifsc' => $data['bank_ifsc'] ?? null,
                    'bank_name' => $data['bank_name'] ?? null,
                    'is_online' => false,
                    'is_busy' => false,
                ];

                if ($role === 'driver') {
                    $profile = Driver::create($fields + [
                        'vehicle_type_id' => $data['vehicle_type_id'],
                        'pan_number' => $data['pan_number'] ?? null,
                        'is_verified' => $approve,
                        'verified_at' => $approve ? now() : null,
                    ]);
                    app(DriverVehicleService::class)->syncFromDriver($profile, failOnConflict: true);
                } else {
                    $services = array_values(array_unique($data['service_types']));
                    $profile = DeliveryPartner::create($fields + [
                        'vehicle_type' => $data['vehicle_type'],
                        'service_type' => $services[0],
                        'service_types' => $services,
                        'current_zone_id' => $data['zone_id'],
                    ]);
                }

                $this->storeDocuments($profile, (array) ($data['documents'] ?? []), $approve ? 'approved' : 'pending', $request->user(), $storedFiles);

                $this->audit->log(
                    $role === 'driver' ? 'DRIVER_ONBOARDED_BY_ADMIN' : 'DELIVERY_PARTNER_ONBOARDED_BY_ADMIN',
                    $profile::class,
                    $profile->id,
                    newValues: ['user_id' => $user->id, 'status' => $fields['status'], 'documents' => count($data['documents'] ?? [])],
                    actor: $request->user(),
                );

                return $profile;
            });
        } catch (VehicleRegistrationConflictException $e) {
            $this->deleteStored($storedFiles);

            return $this->error('Validation failed', ['vehicle_number' => [$e->getMessage()]], 422);
        } catch (\Throwable $e) {
            $this->deleteStored($storedFiles);

            if ($this->isUniqueViolation($e)) {
                return $this->error(AuthService::ACCOUNT_ALREADY_EXISTS_MESSAGE, null, 422);
            }

            return $this->serverError($e);
        }

        $profile->load('user:id,name,email,phone,country_code');

        return $this->success(
            $profile->revealSensitive(),
            $role === 'driver' ? 'Driver onboarded' : 'Delivery partner onboarded',
            201
        );
    }

    private function uploadFor(Request $request, Driver|DeliveryPartner $profile): JsonResponse
    {
        $validator = Validator::make($request->all(), $this->kycDocuments->uploadRules(self::DOCUMENT_TYPES) + [
            'documents' => 'required|array|min:1|max:10',
        ]);
        $this->kycDocuments->rejectNonImagePublicDocuments($validator);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $storedFiles = [];

        try {
            DB::transaction(function () use ($request, $profile, &$storedFiles) {
                $this->storeDocuments($profile, (array) $request->documents, 'pending', $request->user(), $storedFiles);
            });
        } catch (\Throwable $e) {
            $this->deleteStored($storedFiles);

            return $this->serverError($e);
        }

        $this->audit->log('KYC_DOCUMENTS_UPLOADED_BY_ADMIN', $profile::class, $profile->id,
            newValues: ['count' => count($request->documents)], actor: $request->user());

        return $this->success(
            $profile instanceof Driver
                ? VehicleDocument::where('driver_id', $profile->id)->latest('id')->get()
                : $this->presentPartnerDocuments($profile->fresh()),
            'Documents uploaded',
            201
        );
    }

    /**
     * @param  array<int, array{type: string, file: UploadedFile}>  $documents
     * @param  list<array{disk: string, path: string}>  $storedFiles
     */
    private function storeDocuments(Driver|DeliveryPartner $profile, array $documents, string $status, ?User $reviewer, array &$storedFiles): void
    {
        if ($documents === []) {
            return;
        }

        $reviewed = $status !== 'pending';

        if ($profile instanceof Driver) {
            $vehicle = app(DriverVehicleService::class)->syncFromDriver($profile);

            foreach ($documents as $document) {
                $stored = $this->kycDocuments->store($document['file'], $document['type'], 'driver-documents');
                $storedFiles[] = $stored;

                VehicleDocument::create([
                    'driver_id' => $profile->id,
                    'vehicle_id' => $vehicle?->id,
                    'type' => $document['type'],
                    'file_path' => $stored['path'],
                    'filename' => $document['file']->getClientOriginalName(),
                    'status' => $status,
                    'reviewed_at' => $reviewed ? now() : null,
                    'reviewed_by' => $reviewed ? $reviewer?->id : null,
                ]);
            }

            return;
        }

        $locked = DeliveryPartner::whereKey($profile->id)->lockForUpdate()->first() ?? $profile;
        $current = array_values((array) ($locked->documents ?? []));

        foreach ($documents as $document) {
            $stored = $this->kycDocuments->store($document['file'], $document['type'], 'delivery-partner-documents');
            $storedFiles[] = $stored;

            $current[] = [
                'type' => $document['type'],
                'disk' => $stored['disk'],
                'file_path' => $stored['path'],
                'filename' => $document['file']->getClientOriginalName(),
                'status' => $status,
                'reviewed_at' => $reviewed ? now()->toIso8601String() : null,
                'reviewed_by' => $reviewed ? $reviewer?->id : null,
            ];
        }

        $locked->update(['documents' => $current]);
    }

    /**
     * Super admins, or admins who may update or approve this kind of account.
     */
    private function canApprove(User $admin, string $role): bool
    {
        if ($admin->hasRole(EnsureAdminAccess::SUPER_ADMIN_ROLE)) {
            return true;
        }

        $module = $role === 'driver' ? 'drivers' : 'delivery_partners';

        return $admin->hasPermission("{$module}.update") || $admin->hasPermission("{$module}.approve");
    }

    /**
     * @param  list<array{disk: string, path: string}>  $storedFiles
     */
    private function deleteStored(array $storedFiles): void
    {
        foreach ($storedFiles as $stored) {
            Storage::disk($stored['disk'])->delete($stored['path']);
        }
    }

    /**
     * @return array{status: string, rejection_reason: string|null}|JsonResponse
     */
    private function validateReview(Request $request): array|JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'status' => 'required|in:approved,rejected,pending',
            'rejection_reason' => 'required_if:status,rejected|nullable|string|max:500',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $data = $validator->validated();

        return ['status' => $data['status'], 'rejection_reason' => $data['rejection_reason'] ?? null];
    }

    /**
     * @param  array{status: string, rejection_reason: string|null}  $data
     */
    private function logReview(Request $request, Driver|DeliveryPartner|Vendor $owner, int $documentKey, string $oldStatus, array $data): void
    {
        $this->audit->log(
            'KYC_DOCUMENT_'.strtoupper($data['status']),
            $owner::class,
            $owner->id,
            ['document' => $documentKey, 'status' => $oldStatus],
            ['document' => $documentKey] + $data,
            class_basename($owner).' document '.$documentKey.' '.$data['status'].' by admin',
            $data['status'] === 'rejected' ? 'warning' : 'info',
            actor: $request->user(),
        );
    }

    /**
     * Partner documents without file paths or disks (those stay server-side).
     *
     * @return list<array<string, mixed>>
     */
    private function presentPartnerDocuments(DeliveryPartner $partner): array
    {
        return collect(array_values((array) ($partner->documents ?? [])))
            ->map(fn ($document, int $index) => [
                'index' => $index,
                'type' => $document['type'] ?? null,
                'filename' => $document['filename'] ?? null,
                'status' => $document['status'] ?? 'pending',
                'rejection_reason' => $document['rejection_reason'] ?? null,
                'reviewed_at' => $document['reviewed_at'] ?? null,
            ])
            ->all();
    }

    private function referralCode(): string
    {
        do {
            $code = strtoupper(Str::random(6));
        } while (User::where('referral_code', $code)->exists());

        return $code;
    }
}
