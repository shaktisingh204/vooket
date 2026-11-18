<?php

namespace App\Console\Commands;

use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Models\VehicleDocument;
use App\Models\VendorDocument;
use App\Services\KycDocumentService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * One-off move of KYC files uploaded before documents were private.
 *
 * Earlier releases stored every KYC upload on the public disk, where anyone
 * with the path could read it. This moves those files to the private disk
 * (profile photos stay public, they are shown to customers) and records the
 * new disk on the JSON document lists. Safe to re-run: files already moved
 * are skipped.
 */
class PrivatizeKycDocuments extends Command
{
    protected $signature = 'kyc:privatize-documents
                            {--dry-run : Report what would be moved without moving anything}';

    protected $description = 'Move KYC documents from the public disk to the private disk.';

    public function handle(KycDocumentService $documents): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $moved = 0;

        $move = function (string $path) use ($documents, $dryRun, &$moved): bool {
            if ($dryRun) {
                $exists = Storage::disk(KycDocumentService::PUBLIC_DISK)->exists($path);
                $moved += $exists ? 1 : 0;

                return $exists;
            }

            $wasMoved = $documents->moveToPrivateDisk($path);
            $moved += $wasMoved ? 1 : 0;

            return $wasMoved;
        };

        VehicleDocument::query()
            ->whereNotIn('type', KycDocumentService::PUBLIC_TYPES)
            ->lazyById()
            ->each(fn (VehicleDocument $document) => $move((string) $document->file_path));

        VendorDocument::query()
            ->lazyById()
            ->each(fn (VendorDocument $document) => $move((string) $document->file_path));

        foreach ([Driver::class, DeliveryPartner::class] as $model) {
            $model::query()
                ->whereNotNull('documents')
                ->lazyById()
                ->each(function (Driver|DeliveryPartner $profile) use ($move, $dryRun): void {
                    $changed = false;
                    $list = (array) $profile->documents;

                    foreach ($list as $index => $document) {
                        if (! is_array($document)
                            || blank($document['file_path'] ?? null)
                            || in_array($document['type'] ?? null, KycDocumentService::PUBLIC_TYPES, true)
                            || ($document['disk'] ?? null) === KycDocumentService::PRIVATE_DISK) {
                            continue;
                        }

                        if ($move((string) $document['file_path'])) {
                            $list[$index]['disk'] = KycDocumentService::PRIVATE_DISK;
                            $changed = true;
                        }
                    }

                    if ($changed && ! $dryRun) {
                        $profile->forceFill(['documents' => $list])->saveQuietly();
                    }
                });
        }

        $this->info(sprintf('%s %d KYC document(s) to the private disk.', $dryRun ? 'Would move' : 'Moved', $moved));

        return self::SUCCESS;
    }
}
