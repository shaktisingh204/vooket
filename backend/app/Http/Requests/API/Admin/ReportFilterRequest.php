<?php

namespace App\Http\Requests\API\Admin;

use App\Services\Reports\AdminReportService;
use App\Services\Reports\ReportFilters;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class ReportFilterRequest extends FormRequest
{
    /** Longest date range a single report may cover. */
    public const MAX_RANGE_DAYS = 366;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'service' => ['nullable', 'string', Rule::in(['all', ...ReportFilters::SERVICES])],
            'vendor_id' => ['nullable', 'integer', 'exists:vendors,id', 'prohibited_if:service,ride'],
            'zone_id' => ['nullable', 'integer', 'exists:zones,id'],
            'vendor_limit' => ['nullable', 'integer', 'min:1', 'max:500'],
            'type' => ['nullable', 'string', Rule::in(AdminReportService::EXPORT_TYPES)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'vendor_id.prohibited_if' => 'Rides have no vendor, so the ride report takes no vendor filter.',
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $filters = $this->filters();

                if ($filters->from->diffInDays($filters->to->startOfDay()) + 1 > self::MAX_RANGE_DAYS) {
                    $validator->errors()->add('from', 'A report can cover at most '.self::MAX_RANGE_DAYS.' days.');
                }

                if ($filters->to->startOfDay()->gt(CarbonImmutable::today()->addDay())) {
                    $validator->errors()->add('to', 'The report end date cannot be in the future.');
                }

                $this->validateVendorMatchesServiceAndZone($validator, $filters);
            },
        ];
    }

    /**
     * A vendor filter must name a vendor of the selected service (food:
     * restaurant, grocery: grocery) that belongs to the selected zone, so the
     * vendor, service and zone filters can never contradict each other.
     */
    private function validateVendorMatchesServiceAndZone(Validator $validator, ReportFilters $filters): void
    {
        if ($filters->vendorId === null) {
            return;
        }

        $vendor = DB::table('vendors')->where('id', $filters->vendorId)->first(['vendor_type', 'zone_id']);
        if ($vendor === null) {
            return;
        }

        $expectedType = ReportFilters::SERVICE_VENDOR_TYPES[$filters->service] ?? null;
        if ($expectedType !== null && $vendor->vendor_type !== $expectedType) {
            $validator->errors()->add('vendor_id', 'The selected vendor does not offer the selected service.');
        }

        if ($filters->zoneId !== null && (int) $vendor->zone_id !== $filters->zoneId) {
            $validator->errors()->add('vendor_id', 'The selected vendor is not in the selected zone.');
        }
    }

    public function filters(): ReportFilters
    {
        return ReportFilters::fromArray($this->only(['from', 'to', 'service', 'vendor_id', 'zone_id']));
    }
}
