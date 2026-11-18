<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\BaseController;
use App\Models\SosIncident;
use App\Services\Ride\SosIncidentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Admin queue of customer SOS alerts raised during rides.
 */
class SosIncidentController extends BaseController
{
    public function __construct(
        private SosIncidentService $sosIncidents,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'status' => ['sometimes', Rule::in([...SosIncident::STATUSES, 'active'])],
            'ride_id' => 'sometimes|integer',
            'per_page' => 'sometimes|integer|min:1|max:100',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $query = SosIncident::query()->with(['ride:id,ride_number,status,pickup_address,destination_address', 'user:id,name,phone', 'driver.user:id,name,phone']);

        $status = $request->input('status');
        if ($status === 'active') {
            $query->whereIn('status', [SosIncident::STATUS_OPEN, SosIncident::STATUS_ACKNOWLEDGED]);
        } elseif ($status) {
            $query->where('status', $status);
        }

        if ($request->filled('ride_id')) {
            $query->where('ride_id', $request->integer('ride_id'));
        }

        $incidents = $query->latest()->paginate($request->integer('per_page', 20));

        return $this->success($incidents, '', 200, [
            'open_count' => SosIncident::where('status', SosIncident::STATUS_OPEN)->count(),
        ]);
    }

    public function show(SosIncident $sosIncident): JsonResponse
    {
        $sosIncident->load(['ride', 'user:id,name,phone,email', 'driver.user:id,name,phone', 'acknowledger:id,name', 'resolver:id,name']);

        return $this->success($sosIncident);
    }

    public function update(Request $request, SosIncident $sosIncident): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'status' => ['required', Rule::in([SosIncident::STATUS_ACKNOWLEDGED, SosIncident::STATUS_RESOLVED])],
            'admin_notes' => 'sometimes|nullable|string|max:2000',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        if ($sosIncident->status === SosIncident::STATUS_RESOLVED) {
            return $this->error('This SOS incident is already resolved.', null, 422);
        }

        $incident = $this->sosIncidents->updateStatus(
            $sosIncident,
            $request->user(),
            $request->input('status'),
            $request->input('admin_notes'),
        );

        return $this->success($incident, 'SOS incident updated');
    }
}
