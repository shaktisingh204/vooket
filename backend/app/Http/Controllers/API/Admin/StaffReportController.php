<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\BaseController;
use App\Services\AuditService;
use App\Services\Staff\StaffDirectory;
use App\Services\Staff\StaffReportService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Staff daily work and performance reports (module `staff`). Viewing needs
 * `staff.view`; the CSV export additionally needs `staff.export`, checked
 * here because EnsureAdminAccess maps every GET to `view`.
 */
class StaffReportController extends BaseController
{
    public const MAX_DAILY_RANGE_DAYS = 93;

    public const MAX_RANGE_DAYS = 366;

    public function __construct(
        private readonly StaffReportService $reports,
        private readonly StaffDirectory $staff,
        private readonly AuditService $audit,
    ) {}

    public function daily(Request $request): JsonResponse
    {
        $filters = $this->filters($request, self::MAX_DAILY_RANGE_DAYS);

        if ($filters instanceof JsonResponse) {
            return $filters;
        }

        return $this->success(['filters' => $filters, 'rows' => $this->reports->daily($filters)]);
    }

    public function performance(Request $request): JsonResponse
    {
        $filters = $this->filters($request, self::MAX_RANGE_DAYS);

        if ($filters instanceof JsonResponse) {
            return $filters;
        }

        return $this->success(['filters' => $filters] + $this->reports->performance($filters));
    }

    public function export(Request $request): StreamedResponse|JsonResponse
    {
        if (! $this->staff->can($request->user(), 'staff.export')) {
            return $this->error('You do not have permission to export staff reports.', null, 403);
        }

        $type = (string) $request->query('type', 'daily');

        if (! in_array($type, StaffReportService::EXPORT_TYPES, true)) {
            return $this->error('Validation failed', ['type' => ['Unknown report type.']], 422);
        }

        $filters = $this->filters($request, $type === 'daily' ? self::MAX_DAILY_RANGE_DAYS : self::MAX_RANGE_DAYS);

        if ($filters instanceof JsonResponse) {
            return $filters;
        }

        $this->audit->log(
            action: 'staff_reports.exported',
            entityType: 'report',
            description: "Exported staff {$type} report ({$filters['from']} to {$filters['to']})",
            meta: ['type' => $type, 'filters' => $filters],
        );

        $rows = $this->reports->exportRows($filters, $type);
        $filename = sprintf('vooket-staff-%s-report-%s-to-%s.csv', $type, $filters['from'], $filters['to']);

        return response()->streamDownload(function () use ($rows): void {
            $output = fopen('php://output', 'w');
            fwrite($output, "\xEF\xBB\xBF");

            foreach ($rows as $row) {
                fputcsv($output, array_map(self::csvCell(...), $row), ',', '"', '');
            }

            fclose($output);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    /**
     * Validated filters; the range defaults to the last 7 working days.
     *
     * @return array{from: string, to: string, user_id: int|null, department_id: int|null}|JsonResponse
     */
    private function filters(Request $request, int $maxDays): array|JsonResponse
    {
        $validator = Validator::make($request->query(), [
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d|after_or_equal:from',
            'user_id' => 'nullable|integer',
            'department_id' => 'nullable|integer',
            'type' => ['nullable', Rule::in(StaffReportService::EXPORT_TYPES)],
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $data = $validator->validated();
        $tz = StaffDirectory::timezone();
        $to = ! empty($data['to']) ? CarbonImmutable::parse($data['to'], $tz) : CarbonImmutable::now($tz);
        $from = ! empty($data['from']) ? CarbonImmutable::parse($data['from'], $tz) : $to->subDays(6);

        if ($from->gt($to)) {
            return $this->error('Validation failed', ['from' => ['The start date must be on or before the end date.']], 422);
        }

        if ($from->startOfDay()->diffInDays($to->startOfDay()) + 1 > $maxDays) {
            return $this->error('Validation failed', ['from' => ["This report can cover at most {$maxDays} days."]], 422);
        }

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'user_id' => isset($data['user_id']) ? (int) $data['user_id'] : null,
            'department_id' => isset($data['department_id']) ? (int) $data['department_id'] : null,
        ];
    }

    /**
     * Neutralise spreadsheet formula injection in text cells (names are user
     * supplied). Numbers are left untouched.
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
