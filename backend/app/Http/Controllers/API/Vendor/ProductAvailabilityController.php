<?php

namespace App\Http\Controllers\API\Vendor;

use App\Http\Controllers\API\BaseController;
use App\Models\Product;
use App\Models\ProductAvailabilityWindow;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Vendor CRUD for the scheduled availability windows attached to a product
 * (R4-5): a dish that only sells on Sundays, an item returning on a date,
 * a weekend breakfast combo.
 */
class ProductAvailabilityController extends BaseController
{
    public function index(Request $request, int $productId): JsonResponse
    {
        $product = $this->ownedProduct($request, $productId);

        if ($product === null) {
            return $this->error('Product not found', null, 404);
        }

        $windows = $product->availabilityWindows()
            ->orderBy('type')
            ->orderBy('starts_on')
            ->orderBy('starts_at')
            ->get()
            ->map(fn (ProductAvailabilityWindow $window) => $this->payload($window));

        return $this->success(['windows' => $windows]);
    }

    public function store(Request $request, int $productId): JsonResponse
    {
        $product = $this->ownedProduct($request, $productId);

        if ($product === null) {
            return $this->error('Product not found', null, 404);
        }

        $data = $this->validateInput($request);

        if ($data instanceof JsonResponse) {
            return $data;
        }

        $window = $product->availabilityWindows()->create(array_merge($data, [
            'created_by' => $request->user()?->id,
            'updated_by' => $request->user()?->id,
        ]));

        return $this->success($this->payload($window), 'Availability window created', 201);
    }

    public function update(Request $request, int $productId, int $windowId): JsonResponse
    {
        $product = $this->ownedProduct($request, $productId);

        if ($product === null) {
            return $this->error('Product not found', null, 404);
        }

        $window = $product->availabilityWindows()->whereKey($windowId)->first();

        if ($window === null) {
            return $this->error('Availability window not found', null, 404);
        }

        $data = $this->validateInput($request);

        if ($data instanceof JsonResponse) {
            return $data;
        }

        $window->fill(array_merge($data, ['updated_by' => $request->user()?->id]))->save();

        return $this->success($this->payload($window->fresh()), 'Availability window updated');
    }

    public function destroy(Request $request, int $productId, int $windowId): JsonResponse
    {
        $product = $this->ownedProduct($request, $productId);

        if ($product === null) {
            return $this->error('Product not found', null, 404);
        }

        $deleted = $product->availabilityWindows()->whereKey($windowId)->delete();

        if ($deleted === 0) {
            return $this->error('Availability window not found', null, 404);
        }

        return $this->success(null, 'Availability window deleted');
    }

    private function ownedProduct(Request $request, int $productId): ?Product
    {
        $vendorId = $request->user()?->vendor?->id;

        if ($vendorId === null) {
            return null;
        }

        return Product::query()->where('vendor_id', $vendorId)->find($productId);
    }

    /**
     * @return array<string, mixed>|JsonResponse
     */
    private function validateInput(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'type' => 'required|in:'.implode(',', ProductAvailabilityWindow::TYPES),
            'days_of_week' => 'nullable|array',
            'days_of_week.*' => 'integer|min:0|max:6',
            'starts_at' => 'nullable|date_format:H:i',
            'ends_at' => 'nullable|date_format:H:i',
            'starts_on' => 'nullable|date_format:Y-m-d',
            'ends_on' => 'nullable|date_format:Y-m-d',
            'note' => 'nullable|string|max:200',
            'is_active' => 'sometimes|boolean',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $type = (string) $request->input('type');

        if ($type === ProductAvailabilityWindow::TYPE_WEEKLY && empty($request->input('days_of_week'))) {
            return $this->error('A weekly window needs at least one day of the week.', null, 422);
        }

        if ($type === ProductAvailabilityWindow::TYPE_DATE_RANGE && $request->input('starts_on') === null) {
            return $this->error('A date-range window needs starts_on.', null, 422);
        }

        if ($type === ProductAvailabilityWindow::TYPE_ONE_OFF && $request->input('starts_on') === null) {
            return $this->error('A one-off window needs starts_on.', null, 422);
        }

        return [
            'type' => $type,
            'days_of_week' => $request->input('days_of_week'),
            'starts_at' => $request->input('starts_at') === null ? null : (string) $request->input('starts_at').':00',
            'ends_at' => $request->input('ends_at') === null ? null : (string) $request->input('ends_at').':00',
            'starts_on' => $request->input('starts_on'),
            'ends_on' => $request->input('ends_on'),
            'note' => $request->input('note'),
            'is_active' => $request->boolean('is_active', true),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(ProductAvailabilityWindow $window): array
    {
        return [
            'id' => $window->id,
            'product_id' => $window->product_id,
            'type' => $window->type,
            'days_of_week' => $window->days_of_week,
            'starts_at' => $window->starts_at?->format('H:i'),
            'ends_at' => $window->ends_at?->format('H:i'),
            'starts_on' => $window->starts_on?->toDateString(),
            'ends_on' => $window->ends_on?->toDateString(),
            'note' => $window->note,
            'is_active' => (bool) $window->is_active,
            'updated_at' => $window->updated_at?->toIso8601String(),
        ];
    }
}
