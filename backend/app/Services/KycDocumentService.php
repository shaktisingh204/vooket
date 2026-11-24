<?php

namespace App\Services;

use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Models\User;
use App\Models\VehicleDocument;
use App\Models\Vendor;
use App\Models\VendorDocument;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Storage and retrieval of partner / vendor KYC documents.
 *
 * KYC files live on the private `local` disk and are only ever served
 * through the authenticated download route to an admin or the owning user,
 * or through a short-lived signed link minted for one of them.
 * The single exception is the profile photo, which customers are meant to see
 * on their order tracking screen, so it stays on the public disk (in its own
 * `partner-photos` directory, never next to KYC files) and is limited to
 * JPEG/PNG.
 *
 * Uploads are restricted by content (not client extension) to JPEG, PNG and
 * PDF under 5 MB, and downloads are only ever served with one of those MIME
 * types, so an old HTML/SVG upload can never execute in an admin's browser.
 */
class KycDocumentService
{
    public const PRIVATE_DISK = 'local';

    public const PUBLIC_DISK = 'public';

    public const MAX_KILOBYTES = 5120;

    /**
     * Document types that are deliberately public.
     *
     * @var list<string>
     */
    public const PUBLIC_TYPES = ['profile_photo'];

    /**
     * @var array<string, string>
     */
    public const ALLOWED_MIME_TYPES = [
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'pdf' => 'application/pdf',
    ];

    public const OWNER_DRIVER = 'driver';

    public const OWNER_DELIVERY_PARTNER = 'delivery_partner';

    public const OWNER_VENDOR = 'vendor';

    /**
     * Public-disk directory of profile photos. Kept apart from the KYC
     * directories so the web server can refuse every request for those.
     */
    public const PUBLIC_PHOTO_DIRECTORY = 'partner-photos';

    /**
     * Directories KYC uploads have ever been written to. Nothing in them may
     * stay on the public disk.
     *
     * @var list<string>
     */
    public const KYC_DIRECTORIES = ['delivery-partner-documents', 'driver-documents', 'vendor-documents'];

    /**
     * Lifetime of a signed download link.
     */
    public const SIGNED_URL_MINUTES = 10;

    public const MOVE_MOVED = 'moved';

    public const MOVE_ALREADY_PRIVATE = 'already_private';

    public const MOVE_MISSING = 'missing';

    public const MOVE_FAILED = 'failed';

    /**
     * Validation rules for a `documents[]` upload payload.
     *
     * @param  list<string>  $types
     * @return array<string, mixed>
     */
    public function uploadRules(array $types): array
    {
        return [
            'documents' => 'required|array|min:1',
            'documents.*.type' => ['required', 'string', Rule::in($types)],
            'documents.*.file' => [
                'required',
                'file',
                'max:'.self::MAX_KILOBYTES,
                'mimes:'.implode(',', array_keys(self::ALLOWED_MIME_TYPES)),
                'mimetypes:'.implode(',', array_unique(array_values(self::ALLOWED_MIME_TYPES))),
            ],
        ];
    }

    /**
     * Public document types (the profile photo) must be an image, never a PDF.
     */
    public function rejectNonImagePublicDocuments(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            foreach ((array) ($validator->getData()['documents'] ?? []) as $index => $document) {
                if (! is_array($document)) {
                    continue;
                }

                $file = $document['file'] ?? null;

                if (! in_array($document['type'] ?? null, self::PUBLIC_TYPES, true) || ! $file instanceof UploadedFile) {
                    continue;
                }

                if (! in_array($file->getMimeType(), ['image/jpeg', 'image/png'], true)) {
                    $validator->errors()->add("documents.{$index}.file", 'The profile photo must be a JPG or PNG image.');
                }
            }
        });
    }

    /**
     * Store an uploaded document on the disk its type belongs to.
     *
     * @return array{disk: string, path: string}
     */
    public function store(UploadedFile $file, string $type, string $directory): array
    {
        $disk = $this->diskForType($type);

        return [
            'disk' => $disk,
            'path' => $file->store($disk === self::PUBLIC_DISK ? self::PUBLIC_PHOTO_DIRECTORY : $directory, $disk),
        ];
    }

    public function diskForType(string $type): string
    {
        return in_array($type, self::PUBLIC_TYPES, true) ? self::PUBLIC_DISK : self::PRIVATE_DISK;
    }

    /**
     * Public URL of a document stored on the public disk (profile photo).
     * Private documents never get a URL.
     *
     * @param  array<string, mixed>  $document
     */
    public function publicUrl(array $document): ?string
    {
        $path = $this->normalizePath((string) ($document['file_path'] ?? ''));
        $disk = $document['disk'] ?? self::PUBLIC_DISK;

        if ($path === '' || $disk !== self::PUBLIC_DISK || ! in_array($document['type'] ?? null, self::PUBLIC_TYPES, true)) {
            return null;
        }

        return Storage::disk(self::PUBLIC_DISK)->url($path);
    }

    /**
     * Short-lived signed link to a document, for viewers that cannot send the
     * bearer token (an <img>, a new browser tab, the phone's browser). Only
     * hand it to a user who passed {@see canAccess()} for this owner.
     *
     * The signature covers the viewer (for the audit trail) and a fingerprint
     * of the stored path, so a link can never open a different file even if a
     * delivery partner's document list is reordered before it is used.
     *
     * @param  array{disk: string|null, path: string, filename: string|null}  $document
     * @return array{url: string, expires_at: string}
     */
    public function signedUrl(string $ownerType, int $ownerId, int $documentKey, array $document, User $viewer): array
    {
        $expiresAt = now()->addMinutes(self::SIGNED_URL_MINUTES);

        $relative = URL::temporarySignedRoute(
            'kyc-documents.signed',
            $expiresAt,
            [
                'owner' => $ownerType,
                'ownerId' => $ownerId,
                'document' => $documentKey,
                'viewer' => $viewer->id,
                'fp' => $this->fingerprint($document['path']),
            ],
            absolute: false,
        );

        return ['url' => url($relative), 'expires_at' => $expiresAt->toIso8601String()];
    }

    /**
     * Short, non-reversible fingerprint of a stored path.
     */
    public function fingerprint(string $path): string
    {
        return substr(hash_hmac('sha256', $path, (string) config('app.key')), 0, 16);
    }

    /**
     * API path (relative to /api/v1) of the authenticated download route.
     */
    public function downloadPath(string $ownerType, int $ownerId, int $documentKey): string
    {
        return "/kyc-documents/{$ownerType}/{$ownerId}/{$documentKey}";
    }

    /**
     * Turn a stored legacy path (`/storage/x`, `public/x`, a full URL to
     * `/storage/x`) into a path relative to the disk root.
     */
    public function normalizePath(string $path): string
    {
        $path = trim($path);

        if (preg_match('#^https?://#i', $path) === 1) {
            $path = (string) parse_url($path, PHP_URL_PATH);
        }

        $path = ltrim(str_replace('\\', '/', $path), '/');

        foreach (['storage/app/public/', 'storage/app/private/', 'storage/', 'public/'] as $prefix) {
            if (str_starts_with($path, $prefix)) {
                $path = substr($path, strlen($prefix));

                break;
            }
        }

        // Never let a stored path climb out of the disk root.
        if (str_contains('/'.$path.'/', '/../')) {
            return '';
        }

        return $path;
    }

    /**
     * Load the owner (driver, delivery partner or vendor) of a document.
     */
    public function findOwner(string $ownerType, int $ownerId): Driver|DeliveryPartner|Vendor|null
    {
        return match ($ownerType) {
            self::OWNER_DRIVER => Driver::find($ownerId),
            self::OWNER_DELIVERY_PARTNER => DeliveryPartner::find($ownerId),
            self::OWNER_VENDOR => Vendor::find($ownerId),
            default => null,
        };
    }

    /**
     * Admins may read every document; anyone else only their own.
     */
    public function canAccess(User $user, Driver|DeliveryPartner|Vendor $owner): bool
    {
        if ((int) $owner->user_id === (int) $user->id) {
            return true;
        }

        return $user->hasRole('super_admin')
            || $user->hasPermission('kyc.view')
            || ($owner instanceof Driver && $user->hasPermission('drivers.view'))
            || ($owner instanceof DeliveryPartner && $user->hasPermission('delivery_partners.view'))
            || ($owner instanceof Vendor && $user->hasPermission('vendors.view'));
    }

    /**
     * Locate a document of the owner by its key: the vehicle_documents id for
     * a driver, the vendor_documents id for a vendor, and the position in the
     * `documents` JSON list for a delivery partner.
     *
     * @return array{disk: string|null, path: string, filename: string|null}|null
     */
    public function findDocument(Driver|DeliveryPartner|Vendor $owner, int $documentKey): ?array
    {
        if ($owner instanceof Driver) {
            $document = VehicleDocument::whereKey($documentKey)
                ->where(fn ($query) => $query
                    ->where('driver_id', $owner->id)
                    ->orWhereHas('vehicle', fn ($vehicle) => $vehicle->where('driver_id', $owner->id)))
                ->first();

            return $document ? ['disk' => null, 'path' => $this->normalizePath((string) $document->file_path), 'filename' => $document->filename] : null;
        }

        if ($owner instanceof Vendor) {
            $document = VendorDocument::where('vendor_id', $owner->id)->find($documentKey);

            return $document ? ['disk' => null, 'path' => $this->normalizePath((string) $document->file_path), 'filename' => $document->filename] : null;
        }

        $document = array_values((array) ($owner->documents ?? []))[$documentKey] ?? null;

        if (! is_array($document) || blank($document['file_path'] ?? null)) {
            return null;
        }

        return [
            'disk' => $document['disk'] ?? null,
            'path' => $this->normalizePath((string) $document['file_path']),
            'filename' => $document['filename'] ?? null,
        ];
    }

    /**
     * Stream a stored document, as an attachment or (for a signed link opened
     * in a browser) inline. Documents that predate the private disk are still
     * found on the public disk. Anything that is not a JPEG/PNG/PDF is served
     * as an opaque binary attachment so it can never render. The response is
     * never cacheable by a shared cache.
     *
     * @param  array{disk: string|null, path: string, filename: string|null}  $document
     */
    public function download(array $document, bool $inline = false): ?StreamedResponse
    {
        if ($document['path'] === '') {
            return null;
        }

        $disk = $this->resolveDisk($document['disk'], $document['path']);

        if ($disk === null) {
            return null;
        }

        $storage = Storage::disk($disk);
        $mimeType = $storage->mimeType($document['path']);
        $renderable = in_array($mimeType, self::ALLOWED_MIME_TYPES, true);

        if (! $renderable) {
            $mimeType = 'application/octet-stream';
        }

        $filename = $document['filename'] ?: basename($document['path']);

        return $storage->response(
            $document['path'],
            $filename,
            [
                'Content-Type' => $mimeType,
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'private, no-store, max-age=0',
                'Pragma' => 'no-cache',
                'Referrer-Policy' => 'no-referrer',
            ],
            $inline && $renderable ? 'inline' : 'attachment',
        );
    }

    /**
     * Whether the stored file of a document can still be found.
     *
     * @param  array{disk: string|null, path: string, filename: string|null}  $document
     */
    public function exists(array $document): bool
    {
        return $document['path'] !== '' && $this->resolveDisk($document['disk'], $document['path']) !== null;
    }

    /**
     * Move a legacy KYC file from the public disk to the same path on the
     * private disk. The public copy is only deleted once the private copy is
     * verified byte for byte; a failed copy leaves the public file in place.
     *
     * @return self::MOVE_*
     */
    public function moveToPrivateDisk(string $path): string
    {
        $path = $this->normalizePath($path);

        if ($path === '') {
            return self::MOVE_MISSING;
        }

        $public = Storage::disk(self::PUBLIC_DISK);
        $private = Storage::disk(self::PRIVATE_DISK);

        if (! $public->exists($path)) {
            return $private->exists($path) ? self::MOVE_ALREADY_PRIVATE : self::MOVE_MISSING;
        }

        return $this->copyVerifiedThenDelete(self::PUBLIC_DISK, $path, self::PRIVATE_DISK, $path);
    }

    /**
     * Move a profile photo that was stored inside a KYC directory into the
     * public photo directory. Returns the new path, or null when the file could
     * not be moved (it is then left where it was).
     */
    public function moveProfilePhotoOutOfKycDirectory(string $path): ?string
    {
        $path = $this->normalizePath($path);

        if ($path === '' || str_starts_with($path, self::PUBLIC_PHOTO_DIRECTORY.'/')) {
            return $path === '' ? null : $path;
        }

        $target = self::PUBLIC_PHOTO_DIRECTORY.'/'.basename($path);

        return match ($this->copyVerifiedThenDelete(self::PUBLIC_DISK, $path, self::PUBLIC_DISK, $target)) {
            self::MOVE_MOVED => $target,
            // Moved by an earlier run that stopped before the path was rewritten.
            self::MOVE_MISSING => Storage::disk(self::PUBLIC_DISK)->exists($target) ? $target : null,
            default => null,
        };
    }

    /**
     * Whether a path lies inside one of the KYC directories.
     */
    public function isInKycDirectory(string $path): bool
    {
        $path = $this->normalizePath($path);

        foreach (self::KYC_DIRECTORIES as $directory) {
            if (str_starts_with($path, $directory.'/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Copy a file, verify the copy (size and SHA-256), then delete the source.
     * An existing different file at the target is never overwritten.
     *
     * @return self::MOVE_*
     */
    private function copyVerifiedThenDelete(string $fromDisk, string $fromPath, string $toDisk, string $toPath): string
    {
        $source = Storage::disk($fromDisk);
        $target = Storage::disk($toDisk);

        if (! $source->exists($fromPath)) {
            return self::MOVE_MISSING;
        }

        $sourceHash = $this->hashOf($fromDisk, $fromPath);

        if ($target->exists($toPath)) {
            // Copied by an earlier run that stopped before deleting the source.
            if ($sourceHash === null || $this->hashOf($toDisk, $toPath) !== $sourceHash) {
                return self::MOVE_FAILED;
            }
        } else {
            $stream = $source->readStream($fromPath);

            if (! is_resource($stream)) {
                return self::MOVE_FAILED;
            }

            try {
                $written = $target->writeStream($toPath, $stream);
            } catch (\Throwable) {
                $written = false;
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }

            if (! $written || $sourceHash === null
                || $target->size($toPath) !== $source->size($fromPath)
                || $this->hashOf($toDisk, $toPath) !== $sourceHash) {
                // Remove a partial copy; the source stays untouched.
                if ($target->exists($toPath)) {
                    $target->delete($toPath);
                }

                return self::MOVE_FAILED;
            }
        }

        return $source->delete($fromPath) ? self::MOVE_MOVED : self::MOVE_FAILED;
    }

    private function hashOf(string $disk, string $path): ?string
    {
        $stream = Storage::disk($disk)->readStream($path);

        if (! is_resource($stream)) {
            return null;
        }

        try {
            $context = hash_init('sha256');
            hash_update_stream($context, $stream);

            return hash_final($context);
        } finally {
            fclose($stream);
        }
    }

    private function resolveDisk(?string $disk, string $path): ?string
    {
        $candidates = $disk ? [$disk] : [self::PRIVATE_DISK, self::PUBLIC_DISK];

        foreach ($candidates as $candidate) {
            if (in_array($candidate, [self::PRIVATE_DISK, self::PUBLIC_DISK], true) && Storage::disk($candidate)->exists($path)) {
                return $candidate;
            }
        }

        return null;
    }
}
