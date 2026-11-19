<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\BaseController;
use App\Http\Middleware\EnsureAdminAccess;
use App\Http\Requests\API\Admin\ReportFilterRequest;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Reports\AdminReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Admin reports (proposal §8.1): date-range totals with breakdowns by
 * service, vendor, zone and day, plus a streamed CSV export.
 *
 * Viewing needs `reports.view` (enforced by EnsureAdminAccess); exporting
 * additionally needs `reports.export` held through an admin role.
 */
class ReportController extends BaseController
{
    public function __construct(
        private readonly AdminReportService $reports,
        private readonly AuditService $audit,
    ) {}

    public function index(ReportFilterRequest $request): JsonResponse
    {
        return $this->success($this->reports->summary(
            $request->filters(),
            (int) ($request->validated('vendor_limit') ?? 50),
        ));
    }

    /**
     * Vendor and zone choices for the report filters. Served under
     * `reports.view` so a finance admin without `vendors.view` or
     * `zones.view` can still narrow a report. Removed vendors stay listed
     * because their past orders are still reportable.
     */
    public function options(): JsonResponse
    {
        return $this->success([
            'vendors' => DB::table('vendors')
                ->orderBy('business_name')
                ->get(['id', 'business_name', 'vendor_type'])
                ->map(fn (object $vendor) => [
                    'id' => (int) $vendor->id,
                    'name' => (string) $vendor->business_name,
                    'vendor_type' => $vendor->vendor_type,
                ])
                ->all(),
            'zones' => DB::table('zones')
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (object $zone) => ['id' => (int) $zone->id, 'name' => (string) $zone->name])
                ->all(),
        ]);
    }

    public function export(ReportFilterRequest $request): StreamedResponse|JsonResponse
    {
        if (! $this->canExport($request->user())) {
            return $this->error('You do not have permission to export reports.', null, 403);
        }

        $filters = $request->filters();
        $type = (string) ($request->validated('type') ?? 'transactions');
        $filename = sprintf('vooket-%s-report-%s-to-%s.csv', $type, $filters->from->toDateString(), $filters->to->toDateString());

        $this->audit->log(
            action: 'reports.exported',
            entityType: 'report',
            description: "Exported {$type} report ({$filters->from->toDateString()} to {$filters->to->toDateString()})",
            meta: ['type' => $type, 'filters' => $filters->toArray()],
        );

        return response()->streamDownload(function () use ($filters, $type): void {
            $output = fopen('php://output', 'w');
            fwrite($output, "\xEF\xBB\xBF");

            foreach ($this->reports->exportRows($filters, $type) as $index => $row) {
                fputcsv($output, array_map(self::csvCell(...), $row), ',', '"', '');

                if ($index % 500 === 0) {
                    flush();
                }
            }

            fclose($output);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    /**
     * Super admins may always export; anyone else needs `reports.export`
     * from an admin role (a vendor or partner role never counts).
     */
    private function canExport(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        if ($user->hasRole(EnsureAdminAccess::SUPER_ADMIN_ROLE)) {
            return true;
        }

        return $user->roles()
            ->with('permissions:permissions.id,permissions.slug')
            ->get()
            ->filter(fn ($role) => EnsureAdminAccess::isAdminRole($role->slug, (bool) $role->is_system))
            ->flatMap(fn ($role) => $role->permissions->pluck('slug'))
            ->contains('reports.export');
    }

    /**
     * Neutralise spreadsheet formula injection: text cells (vendor and zone
     * names are user supplied) that start with a formula trigger are prefixed
     * with a quote. Numbers are left untouched.
     */
    private static function csvCell(string|int|float|null $value): string|int|float
    {
        if ($value === null) {
            return '';
        }

        if (is_string($value) && ! is_numeric($value) && $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$value;
        }

        return $value;
    }
}
