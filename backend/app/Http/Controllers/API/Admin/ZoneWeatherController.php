<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\BaseController;
use App\Http\Requests\API\Admin\UpdateZoneWeatherRequest;
use App\Models\Zone;
use App\Services\AuditService;
use App\Services\Delivery\ZoneWeatherService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * Admin control for a zone's weather mode, ETA buffer and weather surcharge.
 */
class ZoneWeatherController extends BaseController
{
    public function __construct(
        private ZoneWeatherService $weather,
        private AuditService $audit,
    ) {}

    public function show(Zone $zone): JsonResponse
    {
        return $this->success($this->weather->adminPayload($zone));
    }

    public function update(UpdateZoneWeatherRequest $request, Zone $zone): JsonResponse
    {
        $data = $request->validated();
        $before = $this->weather->adminPayload($zone);

        DB::transaction(function () use ($zone, $data, $request) {
            $this->weather->update($zone, $data, $request->user());

            foreach (['food', 'grocery'] as $service) {
                if (array_key_exists($service.'_surcharge', $data)) {
                    $this->weather->setZoneSurcharge($zone, $service, (float) $data[$service.'_surcharge']);
                }
            }
        });

        $after = $this->weather->adminPayload($zone->fresh());
        $this->audit->updated($zone, $before, $after);

        return $this->success($after, 'Weather mode updated');
    }
}
