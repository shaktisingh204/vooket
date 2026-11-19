<?php

namespace App\Http\Controllers\API;

use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Models\Vendor;
use App\Services\AuditService;
use App\Services\KycDocumentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Authenticated download of private KYC documents. Only an admin or the user
 * who owns the driver / delivery partner / vendor profile may read a file.
 * Every download, and every refused attempt, is written to the audit trail.
 */
class KycDocumentController extends BaseController
{
    public function __construct(
        private KycDocumentService $documents,
        private AuditService $audit,
    ) {}

    public function show(Request $request, string $owner, int $ownerId, int $document): StreamedResponse|JsonResponse
    {
        $profile = $this->documents->findOwner($owner, $ownerId);

        if (! $profile) {
            return $this->error('Document not found', null, 404);
        }

        if (! $this->documents->canAccess($request->user(), $profile)) {
            $this->auditAccess('kyc_document.download_denied', $profile, $owner, $document, null, 'warning', $request);

            return $this->error('Forbidden', null, 403);
        }

        $file = $this->documents->findDocument($profile, $document);
        $response = $file ? $this->documents->download($file) : null;

        if (! $response) {
            return $this->error('Document not found', null, 404);
        }

        $this->auditAccess('kyc_document.downloaded', $profile, $owner, $document, $file['filename'] ?? basename($file['path']), 'info', $request);

        return $response;
    }

    private function auditAccess(
        string $action,
        Driver|DeliveryPartner|Vendor $profile,
        string $ownerType,
        int $documentKey,
        ?string $filename,
        string $level,
        Request $request,
    ): void {
        $selfAccess = (int) $profile->user_id === (int) $request->user()->id;

        $this->audit->log(
            action: $action,
            entityType: $profile::class,
            entityId: $profile->id,
            newValues: array_filter([
                'owner_type' => $ownerType,
                'document' => $documentKey,
                'filename' => $filename,
            ], fn ($value) => $value !== null),
            description: $action === 'kyc_document.downloaded'
                ? 'KYC document downloaded'.($selfAccess ? ' by its owner' : '')
                : 'KYC document download refused',
            level: $level,
            meta: ['self_access' => $selfAccess],
        );
    }
}
