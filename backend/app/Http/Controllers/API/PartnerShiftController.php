<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\API\Admin\PartnerShiftSlotController;
use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Models\PartnerShiftBooking;
use App\Models\PartnerShiftSlot;
use App\Services\PartnerShiftService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

/**
 * R4-9a/b: self-service shift endpoints for the delivery partner and
 * driver apps. Admin CRUD for the slots themselves lives in
 * {@see PartnerShiftSlotController}.
 */
class PartnerShiftController extends BaseController
{
    public function __construct(private readonly PartnerShiftService $shifts) {}

    /**
     * Upcoming open slots (capacity available) for the signed-in partner's
     * service surface. Does not filter by zone yet — the UI picks visually.
     */
    public function listAvailableSlots(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'service' => 'sometimes|string|max:16',
            'from_date' => 'sometimes|date',
            'to_date' => 'sometimes|date|after_or_equal:from_date',
            'zone_id' => 'sometimes|integer',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $from = $request->filled('from_date') ? $request->date('from_date') : now()->startOfDay();
        $to = $request->filled('to_date') ? $request->date('to_date') : now()->addDays(14)->endOfDay();

        $slots = PartnerShiftSlot::query()
            ->whereBetween('shift_date', [$from->toDateString(), $to->toDateString()])
            ->when($request->filled('service'), fn ($q) => $q->where('service', $request->string('service')->toString()))
            ->when($request->filled('zone_id'), fn ($q) => $q->where('zone_id', $request->integer('zone_id')))
            ->orderBy('shift_date')
            ->orderBy('starts_at')
            ->get()
            ->filter(fn (PartnerShiftSlot $slot) => $slot->hasCapacity())
            ->values();

        return $this->success([
            'slots' => $slots->map(fn (PartnerShiftSlot $slot) => [
                'id' => $slot->id,
                'shift_date' => $slot->shift_date->toDateString(),
                'zone_id' => $slot->zone_id,
                'service' => $slot->service,
                'starts_at' => $slot->starts_at->format('H:i:s'),
                'ends_at' => $slot->ends_at->format('H:i:s'),
                'capacity' => (int) $slot->capacity,
                'booked' => $slot->activeBookingCount(),
                'slot_fee' => (float) $slot->slot_fee,
            ])->all(),
        ]);
    }

    /**
     * Book the signed-in partner / driver into a shift slot.
     */
    public function book(Request $request, int $slotId): JsonResponse
    {
        try {
            [$partyType, $subjectId] = $this->resolveParty($request);

            $slot = PartnerShiftSlot::find($slotId);

            if ($slot === null) {
                return $this->error('Shift not found', null, 404);
            }

            $booking = $this->shifts->book(
                slot: $slot,
                partyType: $partyType,
                subjectId: $subjectId,
                paymentReference: $request->string('payment_reference')->toString() ?: null,
            );

            return $this->success([
                'booking' => $this->transformBooking($booking->fresh('shift')),
            ], 'Shift booked', 201);
        } catch (RuntimeException $e) {
            return $this->error($e->getMessage(), null, 409);
        } catch (\Exception $e) {
            return $this->serverError($e);
        }
    }

    /**
     * R4-9b: a partner asks an admin to let them pause mid-shift.
     * `admin_approved_offline` is set to null on the current booking and
     * the admin console picks the request up.
     */
    public function requestOffline(Request $request): JsonResponse
    {
        try {
            $validator = Validator::make($request->all(), [
                'reason' => 'required|string|max:255',
            ]);

            if ($validator->fails()) {
                return $this->error('Validation failed', $validator->errors(), 422);
            }

            [$partyType, $subjectId] = $this->resolveParty($request);

            $booking = $this->shifts->activeBooking($partyType, $subjectId);

            if ($booking === null) {
                return $this->error('You are not on an active shift.', null, 404);
            }

            $this->shifts->requestOffline($booking, $request->string('reason')->toString());

            return $this->success([
                'booking' => $this->transformBooking($booking->fresh('shift')),
            ], 'Offline request submitted');
        } catch (\Exception $e) {
            return $this->serverError($e);
        }
    }

    /**
     * Current + upcoming bookings for the signed-in partner / driver.
     */
    public function myBookings(Request $request): JsonResponse
    {
        try {
            [$partyType, $subjectId] = $this->resolveParty($request);

            $bookings = PartnerShiftBooking::query()
                ->with('shift')
                ->where('party_type', $partyType)
                ->where('subject_id', $subjectId)
                ->whereIn('status', [PartnerShiftBooking::STATUS_BOOKED, PartnerShiftBooking::STATUS_COMPLETED])
                ->get()
                ->filter(fn (PartnerShiftBooking $b) => $b->shift !== null && $b->shift->shift_date->endOfDay()->gte(now()->startOfDay()))
                ->sortBy(fn (PartnerShiftBooking $b) => $b->shift->shift_date->toDateString().' '.$b->shift->starts_at->format('H:i:s'))
                ->values();

            return $this->success([
                'bookings' => $bookings->map(fn (PartnerShiftBooking $b) => $this->transformBooking($b))->all(),
            ]);
        } catch (\Exception $e) {
            return $this->serverError($e);
        }
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function resolveParty(Request $request): array
    {
        $user = $request->user();

        $partner = DeliveryPartner::where('user_id', $user->id)->first();

        if ($partner !== null) {
            return [PartnerShiftBooking::PARTY_DELIVERY_PARTNER, (int) $partner->id];
        }

        $driver = Driver::where('user_id', $user->id)->first();

        if ($driver !== null) {
            return [PartnerShiftBooking::PARTY_DRIVER, (int) $driver->id];
        }

        abort(404, 'No partner or driver profile linked to this account.');
    }

    /**
     * @return array<string, mixed>
     */
    private function transformBooking(PartnerShiftBooking $booking): array
    {
        $shift = $booking->shift;

        return [
            'id' => $booking->id,
            'shift_id' => $booking->shift_id,
            'party_type' => $booking->party_type,
            'status' => $booking->status,
            'fee_paid' => (float) $booking->fee_paid,
            'admin_approved_offline' => $booking->admin_approved_offline,
            'offline_reason' => $booking->offline_reason,
            'shift' => $shift === null ? null : [
                'id' => $shift->id,
                'shift_date' => $shift->shift_date->toDateString(),
                'zone_id' => $shift->zone_id,
                'service' => $shift->service,
                'starts_at' => $shift->starts_at->format('H:i:s'),
                'ends_at' => $shift->ends_at->format('H:i:s'),
                'capacity' => (int) $shift->capacity,
                'slot_fee' => (float) $shift->slot_fee,
            ],
        ];
    }
}
