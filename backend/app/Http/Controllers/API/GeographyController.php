<?php

namespace App\Http\Controllers\API;

use App\Models\District;
use App\Models\State;
use App\Models\Zone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Public State -> District -> Zone lists for vendor registration and the
 * vendor profile. Only places that have at least one active service zone are
 * returned, so a vendor can never pick a location we do not serve.
 */
class GeographyController extends BaseController
{
    public function states(): JsonResponse
    {
        $states = State::query()
            ->where('is_active', true)
            ->whereHas('zones', fn (Builder $q) => $q->where('is_active', true))
            ->orderBy('name')
            ->get(['id', 'name', 'code']);

        return $this->success($states);
    }

    public function districts(Request $request): JsonResponse
    {
        $districts = District::query()
            ->where('is_active', true)
            ->when($request->filled('state_id'), fn (Builder $q) => $q->where('state_id', $request->integer('state_id')))
            ->whereHas('zones', fn (Builder $q) => $q->where('is_active', true))
            ->orderBy('name')
            ->get(['id', 'state_id', 'name']);

        return $this->success($districts);
    }

    public function zones(Request $request): JsonResponse
    {
        $zones = Zone::query()
            ->where('is_active', true)
            ->when($request->filled('state_id'), fn (Builder $q) => $q->where('state_id', $request->integer('state_id')))
            ->when($request->filled('district_id'), fn (Builder $q) => $q->where('district_id', $request->integer('district_id')))
            ->when($request->query('service') === 'food', fn (Builder $q) => $q->where('food_enabled', true))
            ->when($request->query('service') === 'grocery', fn (Builder $q) => $q->where('grocery_enabled', true))
            ->orderBy('name')
            ->get(['id', 'name', 'code', 'city', 'state_id', 'district_id', 'food_enabled', 'grocery_enabled']);

        return $this->success($zones);
    }
}
