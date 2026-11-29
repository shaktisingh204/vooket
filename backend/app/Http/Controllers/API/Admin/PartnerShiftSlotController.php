<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\BaseController;
use App\Models\PartnerShiftSlot;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * R4-9a: admin editor for bookable partner shift slots. Each row defines
 * capacity + optional `slot_fee` for a service on a given date and zone.
 */
class PartnerShiftSlotController extends BaseController
{
    public function index(Request $request): JsonResponse
    {
        $query = PartnerShiftSlot::query()->withCount('bookings');
        if ($date = $request->string('date')->toString()) {
            $query->where('shift_date', $date);
        }
        if ($service = $request->string('service')->toString()) {
            $query->where('service', $service);
        }

        return $this->success([
            'slots' => $query->orderByDesc('shift_date')->orderBy('starts_at')->get(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validateData($request);
        if ($data instanceof JsonResponse) {
            return $data;
        }
        $data['created_by'] = $request->user()?->id;
        $slot = PartnerShiftSlot::create($data);

        return $this->success(['slot' => $slot], 'Slot created', 201);
    }

    public function update(Request $request, int $slot): JsonResponse
    {
        $model = PartnerShiftSlot::find($slot);
        if (! $model) {
            return $this->error('Slot not found', null, 404);
        }
        $data = $this->validateData($request);
        if ($data instanceof JsonResponse) {
            return $data;
        }
        $model->update($data);

        return $this->success(['slot' => $model->fresh()]);
    }

    public function destroy(int $slot): JsonResponse
    {
        $model = PartnerShiftSlot::find($slot);
        if (! $model) {
            return $this->error('Slot not found', null, 404);
        }

        if ($model->bookings()->exists()) {
            return $this->error('Slot has bookings and cannot be deleted', null, 422);
        }
        $model->delete();

        return $this->success(null, 'Slot removed');
    }

    private function validateData(Request $request): array|JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'shift_date' => 'required|date',
            'zone_id' => 'nullable|integer|exists:zones,id',
            'service' => 'required|in:food,grocery,ride',
            'starts_at' => 'required|date_format:H:i:s',
            'ends_at' => 'required|date_format:H:i:s|after:starts_at',
            'capacity' => 'required|integer|min:1',
            'slot_fee' => 'required|numeric|min:0',
        ]);
        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors()->toArray(), 422);
        }

        return $validator->validated();
    }
}
