<?php

namespace App\Http\Controllers\API;

use App\Services\KycDocumentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Authenticated download of private KYC documents. Only an admin or the user
 * who owns the driver / delivery partner / vendor profile may read a file.
 */
class KycDocumentController extends BaseController
{
    public function __construct(private KycDocumentService $documents) {}

    public function show(Request $request, string $owner, int $ownerId, int $document): StreamedResponse|JsonResponse
    {
        $profile = $this->documents->findOwner($owner, $ownerId);

        if (! $profile) {
            return $this->error('Document not found', null, 404);
        }

        if (! $this->documents->canAccess($request->user(), $profile)) {
            return $this->error('Forbidden', null, 403);
        }

        $file = $this->documents->findDocument($profile, $document);
        $response = $file ? $this->documents->download($file) : null;

        if (! $response) {
            return $this->error('Document not found', null, 404);
        }

        return $response;
    }
}
