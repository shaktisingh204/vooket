<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Services\AuditService;
use App\Services\Pricing\PlatformMarkupService;
use Illuminate\Console\Command;

/**
 * Re-price the vendor catalogue from the stored vendor prices with the
 * current platform markup. Existing products were migrated with their price
 * as the vendor price and are NOT re-priced until this runs, so customer
 * prices never change silently: preview with --dry-run first.
 */
class ApplyPlatformMarkup extends Command
{
    protected $signature = 'pricing:apply-markup
                            {--dry-run : Show the new customer prices without saving them}
                            {--vendor= : Only this vendor id}
                            {--service= : Only food or grocery products}';

    protected $description = 'Recompute customer prices from vendor prices with the platform markup (rounded to whole rupees, capped at MRP).';

    public function handle(PlatformMarkupService $markup, AuditService $audit): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $service = $this->option('service');
        $vendorOption = $this->option('vendor');

        if ($service !== null && ! in_array($service, ['food', 'grocery'], true)) {
            $this->error('--service must be food or grocery.');

            return self::INVALID;
        }

        if ($vendorOption !== null && ! ctype_digit((string) $vendorOption)) {
            $this->error('--vendor must be a vendor id.');

            return self::INVALID;
        }

        $vendorId = $vendorOption === null ? null : (int) $vendorOption;

        $summary = $markup->repriceCatalogue(! $dryRun, $vendorId, $service, 50);

        $this->table(
            ['Product', 'Name', 'Vendor price', 'Old price', 'New price', 'Markup %', 'MRP cap'],
            array_map(fn (array $row) => [
                $row['product_id'],
                mb_strimwidth($row['name'], 0, 40, '...'),
                $row['vendor_price'],
                $row['old_price'],
                $row['new_price'],
                $row['markup_rate'] ?? 'off',
                $row['capped_at_mrp'] ? 'yes' : '',
            ], $summary['sample'])
        );

        $this->line(sprintf('Scanned %d product(s); %d %s.', $summary['scanned'], $summary['changed'], $dryRun ? 'would change' : 'changed'));

        if (! $dryRun && $summary['changed'] > 0) {
            $audit->log(
                action: 'pricing.markup.applied',
                entityType: Product::class,
                newValues: ['scanned' => $summary['scanned'], 'changed' => $summary['changed']],
                description: 'Customer prices recomputed from vendor prices (pricing:apply-markup)',
                meta: ['vendor_id' => $vendorId, 'service' => $service, 'via' => 'artisan'],
            );
        }

        $this->info($dryRun
            ? 'Dry run complete. Re-run without --dry-run to save these prices.'
            : 'Customer prices updated.');

        return self::SUCCESS;
    }
}
