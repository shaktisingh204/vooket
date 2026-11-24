<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\BaseController;
use App\Models\District;
use App\Models\State;
use App\Models\Zone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Admin State -> District -> Zone lists (including inactive rows) used by the
 * cascading filters and pickers on the Stores pages, plus district upkeep.
 */
class GeographyController extends BaseController
{
    public function states(): JsonResponse
    {
        $states = State::query()
            ->withCount(['districts', 'zones'])
            ->orderBy('name')
            ->get(['id', 'name', 'code', 'is_active']);

        return $this->success($states);
    }

    public function districts(Request $request): JsonResponse
    {
        $districts = District::query()
            ->with('state:id,name')
            ->withCount('zones')
            ->when($request->filled('state_id'), fn (Builder $q) => $q->where('state_id', $request->integer('state_id')))
            ->orderBy('name')
            ->get(['id', 'state_id', 'name', 'code', 'is_active']);

        return $this->success($districts);
    }

    public function zones(Request $request): JsonResponse
    {
        $zones = Zone::query()
            ->when($request->filled('state_id'), fn (Builder $q) => $q->where('state_id', $request->integer('state_id')))
            ->when($request->filled('district_id'), fn (Builder $q) => $q->where('district_id', $request->integer('district_id')))
            ->orderBy('name')
            ->get(['id', 'name', 'code', 'city', 'state_id', 'district_id', 'food_enabled', 'grocery_enabled', 'is_active']);

        return $this->success($zones);
    }

    public function storeDistrict(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'state_id' => 'required|integer|exists:states,id',
            'name' => [
                'required', 'string', 'max:120',
                Rule::unique('districts', 'name')->where('state_id', $request->input('state_id')),
            ],
            'code' => 'sometimes|nullable|string|max:20',
            'is_active' => 'sometimes|boolean',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $district = District::create($validator->validated());

        return $this->success($district->load('state:id,name'), 'District created', 201);
    }

    public function updateDistrict(Request $request, int $id): JsonResponse
    {
        $district = District::find($id);

        if (! $district) {
            return $this->error('District not found', null, 404);
        }

        $stateId = $request->input('state_id', $district->state_id);

        $validator = Validator::make($request->all(), [
            'state_id' => 'sometimes|integer|exists:states,id',
            'name' => [
                'sometimes', 'string', 'max:120',
                Rule::unique('districts', 'name')->where('state_id', $stateId)->ignore($district->id),
            ],
            'code' => 'sometimes|nullable|string|max:20',
            'is_active' => 'sometimes|boolean',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $district->update($validator->validated());

        return $this->success($district->fresh('state:id,name'), 'District updated');
    }
}
