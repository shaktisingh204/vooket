<?php

namespace App\Http\Requests\API\Vendor;

use App\Services\OrderBillService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Print options for a vendor order bill. Every option is optional: the
 * default is an A4 HTML bill; a thermal bill defaults to an 80mm roll with
 * the kitchen order ticket (KOT) on top.
 */
class OrderBillRequest extends FormRequest
{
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
            'layout' => ['sometimes', 'string', Rule::in(OrderBillService::LAYOUTS)],
            'paper' => ['sometimes', 'integer', Rule::in(OrderBillService::THERMAL_WIDTHS)],
            'format' => ['sometimes', 'string', Rule::in(OrderBillService::FORMATS)],
            'kot' => ['sometimes', 'boolean'],
            'autoprint' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array{layout: string, paper: int, kot: bool, format: string, autoprint: bool}
     */
    public function billOptions(): array
    {
        return [
            'layout' => (string) $this->input('layout', OrderBillService::LAYOUT_A4),
            'paper' => (int) $this->input('paper', 80),
            'kot' => $this->boolean('kot', true),
            'format' => (string) $this->input('format', OrderBillService::FORMAT_HTML),
            'autoprint' => $this->boolean('autoprint'),
        ];
    }
}
