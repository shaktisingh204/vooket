<?php

namespace App\Http\Requests\API\Admin;

use App\Services\Reports\AdminReportService;
use App\Services\Reports\ReportFilters;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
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
            'vendor_id' => ['nullable', 'integer', 'exists:vendors,id'],
            'zone_id' => ['nullable', 'integer', 'exists:zones,id'],
            'vendor_limit' => ['nullable', 'integer', 'min:1', 'max:500'],
            'type' => ['nullable', 'string', Rule::in(AdminReportService::EXPORT_TYPES)],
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
            },
        ];
    }

    public function filters(): ReportFilters
    {
        return ReportFilters::fromArray($this->only(['from', 'to', 'service', 'vendor_id', 'zone_id']));
    }
}
