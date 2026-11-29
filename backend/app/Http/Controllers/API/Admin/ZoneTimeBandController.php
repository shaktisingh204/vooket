<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\BaseController;
use App\Models\Zone;
use App\Models\ZoneTimeBand;
use App\Services\Maps\ZoneTimeBandService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Admin CRUD for the time-of-day bands that shrink a zone's delivery radius
 * and limit payment methods per service (R4-1). The lookup result cache lives
 * at {@see ZoneTimeBandService} and is minute-bucketed, so
 * writes do not need an explicit flush — the next minute reflects the change.
 */
class ZoneTimeBandController extends BaseController
{
    public function index(int $zone): JsonResponse
    {
        if (! Zone::query()->whereKey($zone)->exists()) {
            return $this->error('Zone not found', null, 404);
        }

        $bands = ZoneTimeBand::query()
            ->where('zone_id', $zone)
            ->orderBy('service')
            ->orderBy('day_of_week')
            ->orderBy('starts_at')
            ->get()
            ->map(fn (ZoneTimeBand $band) => $this->payload($band));

        return $this->success(['bands' => $bands]);
    }

    public function store(Request $request, int $zone): JsonResponse
    {
        $model = Zone::find($zone);

        if (! $model) {
            return $this->error('Zone not found', null, 404);
        }

        $data = $this->validateInput($request);

        if ($data instanceof JsonResponse) {
            return $data;
        }

        $overlap = $this->overlapCheck($zone, $data, null);

        if ($overlap !== null) {
            return $this->error($overlap, null, 422);
        }

        $band = ZoneTimeBand::create([
            'zone_id' => $zone,
            'service' => $data['service'],
            'day_of_week' => $data['day_of_week'],
            'starts_at' => $data['starts_at'],
            'ends_at' => $data['ends_at'],
            'radius_km' => $data['radius_km'],
            'cod_enabled' => $data['cod_enabled'],
            'online_enabled' => $data['online_enabled'],
            'label' => $data['label'],
            'priority' => $data['priority'],
            'is_active' => $data['is_active'],
            'created_by' => $request->user()?->id,
            'updated_by' => $request->user()?->id,
        ]);

        return $this->success($this->payload($band), 'Time band created', 201);
    }

    public function update(Request $request, int $zone, int $band): JsonResponse
    {
        $model = ZoneTimeBand::query()->where('zone_id', $zone)->find($band);

        if (! $model) {
            return $this->error('Time band not found', null, 404);
        }

        $data = $this->validateInput($request);

        if ($data instanceof JsonResponse) {
            return $data;
        }

        $overlap = $this->overlapCheck($zone, $data, $band);

        if ($overlap !== null) {
            return $this->error($overlap, null, 422);
        }

        $model->fill([
            'service' => $data['service'],
            'day_of_week' => $data['day_of_week'],
            'starts_at' => $data['starts_at'],
            'ends_at' => $data['ends_at'],
            'radius_km' => $data['radius_km'],
            'cod_enabled' => $data['cod_enabled'],
            'online_enabled' => $data['online_enabled'],
            'label' => $data['label'],
            'priority' => $data['priority'],
            'is_active' => $data['is_active'],
            'updated_by' => $request->user()?->id,
        ])->save();

        return $this->success($this->payload($model->fresh()), 'Time band updated');
    }

    public function destroy(int $zone, int $band): JsonResponse
    {
        $model = ZoneTimeBand::query()->where('zone_id', $zone)->find($band);

        if (! $model) {
            return $this->error('Time band not found', null, 404);
        }

        $model->delete();

        return $this->success(null, 'Time band deleted');
    }

    /**
     * @return array<string, mixed>|JsonResponse
     */
    private function validateInput(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'service' => 'required|in:'.implode(',', ZoneTimeBand::SERVICES),
            'day_of_week' => 'nullable|integer|min:0|max:6',
            'starts_at' => 'required|date_format:H:i',
            'ends_at' => 'required|date_format:H:i|different:starts_at',
            'radius_km' => 'required|numeric|min:0.1|max:200',
            'cod_enabled' => 'sometimes|boolean',
            'online_enabled' => 'sometimes|boolean',
            'label' => 'nullable|string|max:120',
            'priority' => 'sometimes|integer|min:0|max:10000',
            'is_active' => 'sometimes|boolean',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        return [
            'service' => (string) $request->input('service'),
            'day_of_week' => $request->input('day_of_week') === null ? null : (int) $request->input('day_of_week'),
            'starts_at' => (string) $request->input('starts_at').':00',
            'ends_at' => (string) $request->input('ends_at').':00',
            'radius_km' => (float) $request->input('radius_km'),
            'cod_enabled' => $request->boolean('cod_enabled', true),
            'online_enabled' => $request->boolean('online_enabled', true),
            'label' => $request->input('label'),
            'priority' => (int) $request->input('priority', 100),
            'is_active' => $request->boolean('is_active', true),
        ];
    }

    /**
     * Reject a save that would overlap another active band of the same
     * (zone, service, day_of_week). Overlap with the row being edited (its
     * own id) is ignored.
     *
     * @param  array<string, mixed>  $data
     */
    private function overlapCheck(int $zoneId, array $data, ?int $excludeBandId): ?string
    {
        if (! ($data['is_active'] ?? true)) {
            return null;
        }

        $others = ZoneTimeBand::query()
            ->where('zone_id', $zoneId)
            ->where('service', $data['service'])
            ->where('is_active', true)
            ->when($data['day_of_week'] === null, fn ($q) => $q, fn ($q) => $q->where(function ($q2) use ($data) {
                $q2->where('day_of_week', $data['day_of_week'])->orWhereNull('day_of_week');
            }))
            ->when($excludeBandId !== null, fn ($q) => $q->where('id', '!=', $excludeBandId))
            ->get();

        foreach ($others as $other) {
            if ($this->rangesOverlap($data['starts_at'], $data['ends_at'], $other->starts_at->format('H:i:s'), $other->ends_at->format('H:i:s'))) {
                $otherLabel = $other->label ?: ($other->starts_at->format('H:i').'–'.$other->ends_at->format('H:i'));

                return "This band overlaps with another active band ({$otherLabel}).";
            }
        }

        return null;
    }

    /**
     * Two [start, end) wall-clock ranges overlap (handles past-midnight wrap
     * by splitting into two sub-ranges and checking any pair against any
     * pair).
     */
    private function rangesOverlap(string $aStart, string $aEnd, string $bStart, string $bEnd): bool
    {
        $a = $this->splitWrap($aStart, $aEnd);
        $b = $this->splitWrap($bStart, $bEnd);

        foreach ($a as [$a1, $a2]) {
            foreach ($b as [$b1, $b2]) {
                if ($a1 < $b2 && $b1 < $a2) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return array<int, array{0: string, 1: string}>
     */
    private function splitWrap(string $start, string $end): array
    {
        if ($start < $end) {
            return [[$start, $end]];
        }

        // Wraps past midnight into [start, 24:00) + [00:00, end).
        return [[$start, '24:00:00'], ['00:00:00', $end]];
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(ZoneTimeBand $band): array
    {
        return [
            'id' => $band->id,
            'zone_id' => $band->zone_id,
            'service' => $band->service,
            'day_of_week' => $band->day_of_week,
            'starts_at' => $band->starts_at?->format('H:i'),
            'ends_at' => $band->ends_at?->format('H:i'),
            'radius_km' => (float) $band->radius_km,
            'cod_enabled' => (bool) $band->cod_enabled,
            'online_enabled' => (bool) $band->online_enabled,
            'label' => $band->label,
            'priority' => (int) $band->priority,
            'is_active' => (bool) $band->is_active,
            'updated_at' => $band->updated_at?->toIso8601String(),
        ];
    }
}
