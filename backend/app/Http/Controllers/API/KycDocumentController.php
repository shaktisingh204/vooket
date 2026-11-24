<?php

namespace App\Http\Controllers\API;

use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Models\User;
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
 *
 * `show` streams the file to a bearer-token request. `link` mints a
 * ten-minute signed URL for the same caller, which `signed` serves without a
 * token so a browser tab or the phone's viewer can open it. Every response is
 * `Cache-Control: private, no-store`.
 */
class KycDocumentController extends BaseController
{
    public function __construct(
        private KycDocumentService $documents,
        private AuditService $audit,
    ) {}

    public function show(Request $request, string $owner, int $ownerId, int $document): StreamedResponse|JsonResponse
    {
        $resolved = $this->authorizeDocument($request, $owner, $ownerId, $document);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        [$profile, $file] = $resolved;
        $response = $this->documents->download($file);

        if (! $response) {
            return $this->error('Document not found', null, 404);
        }

        $this->auditAccess('kyc_document.downloaded', $profile, $owner, $document, $file['filename'] ?? basename($file['path']), 'info', $request->user());

        return $response;
    }

    /**
     * A short-lived signed URL to the document for the authenticated caller.
     */
    public function link(Request $request, string $owner, int $ownerId, int $document): JsonResponse
    {
        $resolved = $this->authorizeDocument($request, $owner, $ownerId, $document);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        [, $file] = $resolved;

        if (! $this->documents->exists($file)) {
            return $this->error('Document not found', null, 404);
        }

        return $this->success($this->documents->signedUrl($owner, $ownerId, $document, $file, $request->user()));
    }

    /**
     * Serve a document to the holder of a valid signed link (checked by the
     * `signed` middleware). Access is re-checked against the viewer the link
     * was minted for, so a link stops working once that access is revoked.
     */
    public function signed(Request $request, string $owner, int $ownerId, int $document): StreamedResponse|JsonResponse
    {
        $viewer = User::find((int) $request->query('viewer'));
        $profile = $this->documents->findOwner($owner, $ownerId);

        if (! $viewer || ! $profile || ! $this->documents->canAccess($viewer, $profile)) {
            return $this->error('Document not found', null, 404);
        }

        $file = $this->documents->findDocument($profile, $document);

        if (! $file || ! hash_equals($this->documents->fingerprint($file['path']), (string) $request->query('fp'))) {
            return $this->error('Document not found', null, 404);
        }

        $response = $this->documents->download($file, inline: true);

        if (! $response) {
            return $this->error('Document not found', null, 404);
        }

        $this->auditAccess('kyc_document.downloaded', $profile, $owner, $document, $file['filename'] ?? basename($file['path']), 'info', $viewer, signed: true);

        return $response;
    }

    /**
     * @return array{0: Driver|DeliveryPartner|Vendor, 1: array{disk: string|null, path: string, filename: string|null}}|JsonResponse
     */
    private function authorizeDocument(Request $request, string $owner, int $ownerId, int $document): array|JsonResponse
    {
        $profile = $this->documents->findOwner($owner, $ownerId);

        if (! $profile) {
            return $this->error('Document not found', null, 404);
        }

        if (! $this->documents->canAccess($request->user(), $profile)) {
            $this->auditAccess('kyc_document.download_denied', $profile, $owner, $document, null, 'warning', $request->user());

            return $this->error('Forbidden', null, 403);
        }

        $file = $this->documents->findDocument($profile, $document);

        if (! $file) {
            return $this->error('Document not found', null, 404);
        }

        return [$profile, $file];
    }

    private function auditAccess(
        string $action,
        Driver|DeliveryPartner|Vendor $profile,
        string $ownerType,
        int $documentKey,
        ?string $filename,
        string $level,
        User $viewer,
        bool $signed = false,
    ): void {
        $selfAccess = (int) $profile->user_id === (int) $viewer->id;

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
                ? 'KYC document downloaded'.($selfAccess ? ' by its owner' : '').($signed ? ' via a signed link' : '')
                : 'KYC document download refused',
            level: $level,
            meta: ['self_access' => $selfAccess, 'signed_link' => $signed],
            // A signed link carries no session: attribute it to the viewer it was minted for.
            actor: $signed ? $viewer : null,
        );
    }
}
