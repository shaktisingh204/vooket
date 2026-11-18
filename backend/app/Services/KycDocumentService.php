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
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Storage and retrieval of partner / vendor KYC documents.
 *
 * KYC files live on the private `local` disk and are only ever served
 * through the authenticated download route to an admin or the owning user.
 * The single exception is the profile photo, which customers are meant to see
 * on their order tracking screen, so it stays on the public disk and is
 * limited to JPEG/PNG.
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
            'path' => $file->store($directory, $disk),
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
        $path = $document['file_path'] ?? null;
        $disk = $document['disk'] ?? self::PUBLIC_DISK;

        if (blank($path) || $disk !== self::PUBLIC_DISK || ! in_array($document['type'] ?? null, self::PUBLIC_TYPES, true)) {
            return null;
        }

        return Storage::disk(self::PUBLIC_DISK)->url($path);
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

            return $document ? ['disk' => null, 'path' => $document->file_path, 'filename' => $document->filename] : null;
        }

        if ($owner instanceof Vendor) {
            $document = VendorDocument::where('vendor_id', $owner->id)->find($documentKey);

            return $document ? ['disk' => null, 'path' => $document->file_path, 'filename' => $document->filename] : null;
        }

        $document = array_values((array) ($owner->documents ?? []))[$documentKey] ?? null;

        if (! is_array($document) || blank($document['file_path'] ?? null)) {
            return null;
        }

        return [
            'disk' => $document['disk'] ?? null,
            'path' => (string) $document['file_path'],
            'filename' => $document['filename'] ?? null,
        ];
    }

    /**
     * Stream a stored document as an attachment. Documents that predate the
     * private disk are still found on the public disk. Anything that is not a
     * JPEG/PNG/PDF is served as an opaque binary so it can never render.
     *
     * @param  array{disk: string|null, path: string, filename: string|null}  $document
     */
    public function download(array $document): ?StreamedResponse
    {
        $disk = $this->resolveDisk($document['disk'], $document['path']);

        if ($disk === null) {
            return null;
        }

        $storage = Storage::disk($disk);
        $mimeType = $storage->mimeType($document['path']);

        if (! in_array($mimeType, self::ALLOWED_MIME_TYPES, true)) {
            $mimeType = 'application/octet-stream';
        }

        return $storage->download($document['path'], $document['filename'] ?: basename($document['path']), [
            'Content-Type' => $mimeType,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * Move a legacy KYC file from the public disk to the private disk.
     * Returns false when there is nothing on the public disk to move.
     */
    public function moveToPrivateDisk(string $path): bool
    {
        $public = Storage::disk(self::PUBLIC_DISK);

        if (blank($path) || ! $public->exists($path)) {
            return false;
        }

        $stream = $public->readStream($path);
        Storage::disk(self::PRIVATE_DISK)->writeStream($path, $stream);

        if (is_resource($stream)) {
            fclose($stream);
        }

        $public->delete($path);

        return true;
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
