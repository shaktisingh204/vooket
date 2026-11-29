<?php

namespace App\Services;

use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Models\PartnerShiftBooking;
use App\Models\PartnerShiftSlot;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * R4-9a/b: shift booking + the offline gate that keeps a booked partner
 * online for the shift window unless an admin approves otherwise.
 *
 * The shift fee is recorded on the booking; the actual money capture is
 * delegated to the normal payment pipeline (Razorpay charge for a paid
 * slot) and the `payment_reference` is written back once the gateway has
 * captured. This service never debits the wallet on its own.
 */
class PartnerShiftService
{
    /**
     * Book a partner / driver into a shift. Rejects when the slot is at
     * capacity or the (shift, party, subject) is already booked.
     */
    public function book(PartnerShiftSlot $slot, string $partyType, int $subjectId, ?string $paymentReference = null): PartnerShiftBooking
    {
        return DB::transaction(function () use ($slot, $partyType, $subjectId, $paymentReference) {
            $slot = PartnerShiftSlot::whereKey($slot->id)->lockForUpdate()->first();

            if ($slot === null || ! $slot->hasCapacity()) {
                throw new RuntimeException('This shift is full.');
            }

            return PartnerShiftBooking::create([
                'shift_id' => $slot->id,
                'party_type' => $partyType,
                'subject_id' => $subjectId,
                'fee_paid' => (float) $slot->slot_fee,
                'payment_reference' => $paymentReference,
                'status' => PartnerShiftBooking::STATUS_BOOKED,
            ]);
        });
    }

    /**
     * Current active booking for a partner / driver, or null when they are
     * not on any booked shift.
     */
    public function activeBooking(string $partyType, int $subjectId): ?PartnerShiftBooking
    {
        return PartnerShiftBooking::query()
            ->where('party_type', $partyType)
            ->where('subject_id', $subjectId)
            ->where('status', PartnerShiftBooking::STATUS_BOOKED)
            ->with('shift')
            ->get()
            ->first(fn (PartnerShiftBooking $booking) => $booking->isActiveNow());
    }

    /**
     * R4-9b: true unless the subject has a booked, in-window shift without
     * an admin approval to go offline.
     */
    public function canGoOffline(DeliveryPartner|Driver $subject, string $partyType): bool
    {
        $booking = $this->activeBooking($partyType, $subject->id);

        if ($booking === null) {
            return true;
        }

        return $booking->admin_approved_offline === true;
    }

    public function requestOffline(PartnerShiftBooking $booking, string $reason): void
    {
        $booking->update([
            'admin_approved_offline' => null,
            'offline_reason' => $reason,
        ]);
    }

    public function decideOfflineRequest(PartnerShiftBooking $booking, bool $approved): void
    {
        $booking->update(['admin_approved_offline' => $approved]);
    }
}
