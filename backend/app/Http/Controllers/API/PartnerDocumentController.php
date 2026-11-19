<?php

namespace App\Http\Controllers\API;

use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Models\VehicleDocument;
use App\Services\KycDocumentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Self-service list of a driver's or delivery partner's uploaded KYC
 * documents with each document's review status (proposal §5 verification).
 *
 * Admins review the application as a whole, so a document stays `pending` on
 * its own row until the profile is decided. The status shown here folds that
 * decision in: a document uploaded before the profile was approved reads as
 * approved, one uploaded before a rejection reads as rejected (with the
 * reason), and anything uploaded after the last review is still pending.
 * File paths are never returned; files are opened through the authenticated
 * KYC download route.
 */
class PartnerDocumentController extends BaseController
{
    /**
     * Document types a driver / partner can upload (matches uploadDocuments).
     *
     * @var list<string>
     */
    public const DOCUMENT_TYPES = ['license', 'rc', 'insurance', 'aadhar', 'profile_photo'];

    /**
     * Profile states that are not an approval.
     *
     * @var list<string>
     */
    private const UNAPPROVED_STATUSES = ['pending', 'rejected', 'suspended', 'under_review', 'inactive'];

    public function driver(Request $request): JsonResponse
    {
        $driver = Driver::with('vehicles:id,driver_id')->where('user_id', $request->user()->id)->first();

        if (! $driver) {
            return $this->error('Driver profile not found', null, 404);
        }

        $documents = VehicleDocument::query()
            ->where(fn ($query) => $query
                ->where('driver_id', $driver->id)
                ->orWhereIn('vehicle_id', $driver->vehicles->pluck('id')))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn (VehicleDocument $document): array => $this->present(
                key: $document->id,
                type: (string) $document->type,
                filename: $document->filename,
                path: (string) $document->file_path,
                rawStatus: $document->status,
                rejectionReason: $document->rejection_reason,
                uploadedAt: $document->created_at,
                profile: $driver,
                ownerType: KycDocumentService::OWNER_DRIVER,
            ))
            ->values()
            ->all();

        return $this->success($this->payload($driver, $documents));
    }

    public function deliveryPartner(Request $request): JsonResponse
    {
        $partner = DeliveryPartner::where('user_id', $request->user()->id)->first();

        if (! $partner) {
            return $this->error('Delivery partner profile not found', null, 404);
        }

        $documents = [];

        // The download route addresses a partner document by its position in
        // the stored `documents` list, so keep that index as the key.
        foreach (array_values((array) ($partner->documents ?? [])) as $index => $document) {
            if (! is_array($document) || blank($document['file_path'] ?? null)) {
                continue;
            }

            $documents[] = $this->present(
                key: $index,
                type: (string) ($document['type'] ?? 'document'),
                filename: $document['filename'] ?? null,
                path: (string) $document['file_path'],
                rawStatus: $document['status'] ?? null,
                rejectionReason: $document['rejection_reason'] ?? null,
                uploadedAt: filled($document['uploaded_at'] ?? null) ? Carbon::parse($document['uploaded_at']) : null,
                profile: $partner,
                ownerType: KycDocumentService::OWNER_DELIVERY_PARTNER,
            );
        }

        // Newest first, like the driver list.
        $documents = array_reverse($documents);

        return $this->success($this->payload($partner, $documents));
    }

    /**
     * @param  list<array<string, mixed>>  $documents
     * @return array{application_status: string, reviewed_at: string|null, rejection_reason: string|null, document_types: list<string>, missing_types: list<string>, documents: list<array<string, mixed>>}
     */
    private function payload(Driver|DeliveryPartner $profile, array $documents): array
    {
        $uploadedTypes = array_unique(array_column($documents, 'type'));

        return [
            'application_status' => strtolower((string) ($profile->status ?: 'pending')),
            'reviewed_at' => $profile->reviewed_at?->toIso8601String(),
            'rejection_reason' => $profile->rejection_reason,
            'document_types' => self::DOCUMENT_TYPES,
            'missing_types' => array_values(array_diff(self::DOCUMENT_TYPES, $uploadedTypes)),
            'documents' => $documents,
        ];
    }

    /**
     * @return array{key: int, type: string, filename: string|null, file_kind: string, status: string, rejection_reason: string|null, uploaded_at: string|null, download_path: string}
     */
    private function present(
        int $key,
        string $type,
        ?string $filename,
        string $path,
        ?string $rawStatus,
        ?string $rejectionReason,
        ?Carbon $uploadedAt,
        Driver|DeliveryPartner $profile,
        string $ownerType,
    ): array {
        $status = $this->effectiveStatus($rawStatus, $uploadedAt, $profile);

        return [
            'key' => $key,
            'type' => $type,
            'filename' => $filename,
            'file_kind' => $this->fileKind($filename, $path),
            'status' => $status,
            'rejection_reason' => $status === 'rejected' ? ($rejectionReason ?: $profile->rejection_reason) : null,
            'uploaded_at' => $uploadedAt?->toIso8601String(),
            'download_path' => "/kyc-documents/{$ownerType}/{$profile->id}/{$key}",
        ];
    }

    /**
     * A document's own status wins once it has been reviewed individually;
     * otherwise the profile decision applies to documents uploaded before it.
     */
    private function effectiveStatus(?string $rawStatus, ?Carbon $uploadedAt, Driver|DeliveryPartner $profile): string
    {
        $raw = strtolower((string) ($rawStatus ?: 'pending'));

        if ($raw === 'verified') {
            return 'approved';
        }

        if ($raw !== 'pending') {
            return $raw;
        }

        $profileStatus = strtolower((string) ($profile->status ?: 'pending'));
        $reviewedAt = $profile->reviewed_at;
        $reviewedAfterUpload = $uploadedAt === null || $reviewedAt === null || $reviewedAt->gte($uploadedAt);

        if ($profileStatus === 'rejected') {
            return $reviewedAt !== null && $reviewedAfterUpload ? 'rejected' : 'pending';
        }

        if (! in_array($profileStatus, self::UNAPPROVED_STATUSES, true) && $reviewedAfterUpload) {
            return 'approved';
        }

        return 'pending';
    }

    private function fileKind(?string $filename, string $path): string
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION) ?: pathinfo((string) $filename, PATHINFO_EXTENSION));

        return match ($extension) {
            'jpg', 'jpeg', 'png' => 'image',
            'pdf' => 'pdf',
            default => 'file',
        };
    }
}
