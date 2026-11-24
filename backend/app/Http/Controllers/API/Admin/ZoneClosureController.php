<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\BaseController;
use App\Models\Zone;
use App\Models\ZoneServiceClosure;
use App\Services\Maps\ZoneClosureService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Admin control of temporary zone service pauses ("Pause service" on the
 * Service zones page): pause Food / Grocery / Ride / all in a zone with a
 * reason and planned reopen time, reopen early, read the pause log, and edit
 * the preset reason list.
 */
class ZoneClosureController extends BaseController
{
    public function __construct(protected ZoneClosureService $closures) {}

    public function reasons(): JsonResponse
    {
        return $this->success(['reasons' => $this->closures->reasons()]);
    }

    public function updateReasons(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'reasons' => 'required|array|min:1|max:30',
            'reasons.*' => 'required',
            'reasons.*.label' => 'sometimes|required|string|max:120',
            'reasons.*.code' => 'sometimes|nullable|string|max:60',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $reasons = $this->closures->updateReasons($request->input('reasons'));

        return $this->success(['reasons' => $reasons], 'Pause reasons updated');
    }

    /**
     * Pause log for one zone (active and past pauses), newest first.
     */
    public function index(Request $request, int $zone): JsonResponse
    {
        if (! Zone::query()->whereKey($zone)->exists()) {
            return $this->error('Zone not found', null, 404);
        }

        $closures = ZoneServiceClosure::query()
            ->with(['zone:id,name', 'closer:id,name', 'reopener:id,name'])
            ->where('zone_id', $zone)
            ->latest('closed_at')
            ->latest('id')
            ->paginate(min(100, max(1, $request->integer('per_page', 20))));

        $closures->setCollection(
            $closures->getCollection()->map(fn (ZoneServiceClosure $closure) => $this->closures->adminPayload($closure))
        );

        return $this->success($closures);
    }

    public function store(Request $request, int $zone): JsonResponse
    {
        $model = Zone::find($zone);

        if (! $model) {
            return $this->error('Zone not found', null, 404);
        }

        $validator = Validator::make($request->all(), [
            'service' => 'required|in:'.implode(',', ZoneClosureService::SERVICES),
            'reason_code' => 'required|string|max:60',
            'message' => 'nullable|string|max:500',
            'until_further_notice' => 'sometimes|boolean',
            'reopens_at' => 'nullable|date',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        try {
            $closure = $this->closures->close($model, [
                'service' => (string) $request->input('service'),
                'reason_code' => (string) $request->input('reason_code'),
                'message' => $request->input('message'),
                'reopens_at' => $request->input('reopens_at'),
                'until_further_notice' => $request->boolean('until_further_notice'),
            ], $request->user());
        } catch (ValidationException $e) {
            return $this->error('Validation failed', $e->errors(), 422);
        }

        return $this->success($this->closures->adminPayload($closure), 'Service paused', 201);
    }

    public function reopen(Request $request, int $zone, int $closure): JsonResponse
    {
        $model = ZoneServiceClosure::query()->where('zone_id', $zone)->find($closure);

        if (! $model) {
            return $this->error('Pause not found', null, 404);
        }

        if ($model->reopened_at !== null) {
            return $this->error('This pause has already ended', null, 422);
        }

        $model = $this->closures->reopen($model, $request->user());

        return $this->success($this->closures->adminPayload($model), 'Service reopened');
    }
}
