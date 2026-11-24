<?php

namespace App\Console\Commands;

use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Models\VehicleDocument;
use App\Models\VendorDocument;
use App\Services\KycDocumentService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Move KYC / identity / bank-proof files off the public disk.
 *
 * Earlier releases stored every KYC upload on the public disk, where anyone
 * with the URL could open it. For each stored document this copies the file
 * to the same path on the private disk, verifies the copy (size + SHA-256),
 * rewrites the stored path (and the `disk` of JSON document lists), and only
 * then deletes the public copy. A file that could not be copied and verified
 * is never deleted.
 *
 * Profile photos are meant to be public (customers see them while tracking),
 * so they stay on the public disk but are moved out of the KYC directories
 * into `partner-photos/`. Finally any file still left in a KYC directory on
 * the public disk (an orphan no row points to) is moved to the private disk
 * the same way.
 *
 * Idempotent: a re-run finds nothing on the public disk and changes nothing,
 * and a run that stopped half-way is completed by the next one. Both disks
 * live under storage/app, which is a single Docker volume, so this works the
 * same in the container (`docker compose exec app php artisan ...`).
 */
class MakeDocumentsPrivate extends Command
{
    protected $signature = 'documents:make-private
                            {--dry-run : Report what would be moved without changing anything}';

    protected $description = 'Move KYC / identity documents from the public disk to the private disk.';

    /**
     * @var list<string>
     */
    protected $aliases = ['kyc:privatize-documents'];

    /**
     * @var array<string, int>
     */
    private array $counts = [];

    private bool $dryRun = false;

    /**
     * Paths already counted by a dry run, so the orphan sweep skips them.
     *
     * @var array<string, true>
     */
    private array $seen = [];

    public function __construct(private KycDocumentService $documents)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $this->dryRun = (bool) $this->option('dry-run');
        $this->counts = [
            'scanned' => 0,
            'moved' => 0,
            'already_private' => 0,
            'missing' => 0,
            'failed' => 0,
            'paths_rewritten' => 0,
            'photos_moved' => 0,
            'orphans_moved' => 0,
        ];

        $this->migrateTable(VehicleDocument::class);
        $this->migrateTable(VendorDocument::class);
        $this->migrateDocumentLists(Driver::class);
        $this->migrateDocumentLists(DeliveryPartner::class);
        $this->migrateOrphans();

        $this->table(['result', 'count'], collect($this->counts)->map(fn (int $count, string $key) => [$key, $count])->values()->all());

        Log::info('documents:make-private '.($this->dryRun ? 'dry run' : 'finished'), $this->counts);

        if ($this->counts['failed'] > 0) {
            $this->error("{$this->counts['failed']} file(s) could not be copied and verified; their public copies were left in place. Re-run after fixing the cause.");

            return self::FAILURE;
        }

        $this->info(sprintf(
            '%s %d document(s) to the private disk.',
            $this->dryRun ? 'Would move' : 'Moved',
            $this->counts['moved'] + $this->counts['orphans_moved'],
        ));

        return self::SUCCESS;
    }

    /**
     * Rows of vehicle_documents / vendor_documents, one file per row.
     *
     * @param  class-string<VehicleDocument|VendorDocument>  $model
     */
    private function migrateTable(string $model): void
    {
        $model::query()->lazyById()->each(function (VehicleDocument|VendorDocument $document): void {
            $stored = (string) $document->file_path;

            if (blank($stored)) {
                return;
            }

            $this->counts['scanned']++;
            $result = $this->migrateFile((string) $document->type, $stored);

            if ($result['path'] !== null && $result['path'] !== $stored && ! $this->dryRun) {
                $document->forceFill(['file_path' => $result['path']])->saveQuietly();
                $this->counts['paths_rewritten']++;
            }
        });
    }

    /**
     * The `documents` JSON list of drivers and delivery partners.
     *
     * @param  class-string<Driver|DeliveryPartner>  $model
     */
    private function migrateDocumentLists(string $model): void
    {
        $model::query()->whereNotNull('documents')->select('id')->lazyById()->each(function (Driver|DeliveryPartner $row) use ($model): void {
            $profile = $model::find($row->id);
            $changes = [];

            foreach (array_values((array) ($profile?->documents ?? [])) as $document) {
                if (! is_array($document) || blank($document['file_path'] ?? null)) {
                    continue;
                }

                $stored = (string) $document['file_path'];
                $this->counts['scanned']++;
                $result = $this->migrateFile((string) ($document['type'] ?? ''), $stored);

                if ($result['path'] !== null && ($result['path'] !== $stored || ($document['disk'] ?? null) !== $result['disk'])) {
                    $changes[$stored] = $result;
                }
            }

            if ($changes === [] || $this->dryRun) {
                return;
            }

            // Re-read under a lock so a document uploaded meanwhile is kept.
            DB::transaction(function () use ($model, $row, $changes): void {
                $locked = $model::whereKey($row->id)->lockForUpdate()->first();

                if (! $locked) {
                    return;
                }

                $list = (array) $locked->documents;

                foreach ($list as $index => $document) {
                    $change = is_array($document) ? ($changes[(string) ($document['file_path'] ?? '')] ?? null) : null;

                    if ($change === null) {
                        continue;
                    }

                    $list[$index]['file_path'] = $change['path'];
                    $list[$index]['disk'] = $change['disk'];
                    $this->counts['paths_rewritten']++;
                }

                $locked->forceFill(['documents' => $list])->saveQuietly();
            });
        });
    }

    /**
     * Move one stored file to where it belongs. Returns the path to store
     * (null: leave the row as it is) and the disk it is now on.
     *
     * @return array{path: string|null, disk: string}
     */
    private function migrateFile(string $type, string $stored): array
    {
        $path = $this->documents->normalizePath($stored);

        if ($path === '') {
            $this->counts['missing']++;

            return ['path' => null, 'disk' => KycDocumentService::PRIVATE_DISK];
        }

        $this->seen[$path] = true;

        if (in_array($type, KycDocumentService::PUBLIC_TYPES, true)) {
            return $this->migrateProfilePhoto($path);
        }

        if ($this->dryRun) {
            $this->countDryRun($path);

            return ['path' => null, 'disk' => KycDocumentService::PRIVATE_DISK];
        }

        $result = $this->documents->moveToPrivateDisk($path);
        $this->record($result, $path);

        return [
            'path' => in_array($result, [KycDocumentService::MOVE_MOVED, KycDocumentService::MOVE_ALREADY_PRIVATE], true) ? $path : null,
            'disk' => KycDocumentService::PRIVATE_DISK,
        ];
    }

    /**
     * @return array{path: string|null, disk: string}
     */
    private function migrateProfilePhoto(string $path): array
    {
        $public = ['path' => null, 'disk' => KycDocumentService::PUBLIC_DISK];

        if (! $this->documents->isInKycDirectory($path)) {
            return $public;
        }

        if ($this->dryRun) {
            $this->counts['photos_moved'] += Storage::disk(KycDocumentService::PUBLIC_DISK)->exists($path) ? 1 : 0;

            return $public;
        }

        $target = $this->documents->moveProfilePhotoOutOfKycDirectory($path);

        if ($target === null) {
            if (Storage::disk(KycDocumentService::PUBLIC_DISK)->exists($path)) {
                $this->counts['failed']++;
                Log::warning('documents:make-private could not move a profile photo out of a KYC directory', ['path' => $path]);
            } else {
                $this->counts['missing']++;
            }

            return $public;
        }

        $this->counts['photos_moved']++;

        return ['path' => $target, 'disk' => KycDocumentService::PUBLIC_DISK];
    }

    /**
     * Files left in a KYC directory on the public disk that no row points to.
     */
    private function migrateOrphans(): void
    {
        $public = Storage::disk(KycDocumentService::PUBLIC_DISK);

        foreach (KycDocumentService::KYC_DIRECTORIES as $directory) {
            foreach ($public->allFiles($directory) as $path) {
                if (str_starts_with(basename($path), '.')) {
                    continue;
                }

                if ($this->dryRun) {
                    $this->counts['orphans_moved'] += isset($this->seen[$path]) ? 0 : 1;

                    continue;
                }

                $result = $this->documents->moveToPrivateDisk($path);

                if ($result === KycDocumentService::MOVE_MOVED) {
                    $this->counts['orphans_moved']++;
                } elseif ($result === KycDocumentService::MOVE_FAILED) {
                    $this->record($result, $path);
                }
            }
        }
    }

    private function countDryRun(string $path): void
    {
        if (Storage::disk(KycDocumentService::PUBLIC_DISK)->exists($path)) {
            $this->counts['moved']++;
        } elseif (Storage::disk(KycDocumentService::PRIVATE_DISK)->exists($path)) {
            $this->counts['already_private']++;
        } else {
            $this->counts['missing']++;
        }
    }

    private function record(string $result, string $path): void
    {
        $this->counts[$result]++;

        if ($result === KycDocumentService::MOVE_FAILED) {
            Log::warning('documents:make-private could not copy and verify a document; the public copy was kept', ['path' => $path]);
            $this->warn("Could not move {$path}; the public copy was kept.");
        }
    }
}
