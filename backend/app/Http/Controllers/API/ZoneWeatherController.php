<?php

namespace App\Http\Controllers\API;

use App\Services\Delivery\ZoneWeatherService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Public weather state for the customer's delivery location. Drives the home
 * weather banner; returns normal mode outside every zone.
 */
class ZoneWeatherController extends BaseController
{
    public function __construct(private ZoneWeatherService $weather) {}

    public function show(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $zone = $this->weather->zoneAt((float) $request->input('latitude'), (float) $request->input('longitude'));

        return $this->success($this->weather->publicPayload($zone));
    }
}
