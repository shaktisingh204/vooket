<?php

namespace App\Http\Controllers\API;

use App\Exceptions\AreaVoteRejectedException;
use App\Models\ServiceAreaVote;
use App\Services\Geography\ServiceAreaVoteService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Public "Vote to bring Vooket to your area" endpoints shown on the
 * unserved-location screen of the customer app and web.
 *
 * Guests identify with a client-generated device id (`X-Device-Id` header or
 * `device_id` field); it is stored only as an HMAC. A signed-in customer is
 * read from the optional bearer token.
 */
class ServiceAreaVoteController extends BaseController
{
    public function __construct(protected ServiceAreaVoteService $votes) {}

    /** GET /service-area-votes?latitude=&longitude= — votes already cast for that area. */
    public function show(Request $request): JsonResponse
    {
        $validator = Validator::make($request->query(), [
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
            'device_id' => 'sometimes|nullable|string|max:128',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        return $this->success($this->votes->summary(
            (float) $request->query('latitude'),
            (float) $request->query('longitude'),
            $request->user('sanctum'),
            $this->deviceId($request),
        ));
    }

    /** POST /service-area-votes — add this customer's vote (once per area). */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user('sanctum');
        $data = $request->all();
        $data['device_id'] = $this->deviceId($request);

        $validator = Validator::make($data, [
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
            'service' => ['sometimes', 'nullable', Rule::in(ServiceAreaVote::SERVICES)],
            // Guests are counted per device; a signed-in vote is per account.
            'device_id' => [$user ? 'nullable' : 'required', 'string', 'min:8', 'max:128'],
        ], [
            'device_id.required' => 'Could not identify this device. Please update the app or sign in to vote.',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        try {
            $result = $this->votes->vote(
                (float) $data['latitude'],
                (float) $data['longitude'],
                (string) ($data['service'] ?? 'all'),
                $user,
                $data['device_id'],
                $request->ip(),
            );
        } catch (AreaVoteRejectedException $e) {
            return $this->error($e->getMessage(), ['reason' => [$e->reason]], $e->status);
        }

        $created = $result['created'];
        unset($result['created']);
        $result['already_voted'] = ! $created;

        return $this->success(
            $result,
            $created ? "Thanks! You've voted for {$result['area']['label']}" : "You've already voted for {$result['area']['label']}",
            $created ? 201 : 200,
        );
    }

    /** GET /service-areas/zones — served-zone geometry for the customer map. */
    public function zones(): JsonResponse
    {
        return $this->success($this->votes->servedZones());
    }

    private function deviceId(Request $request): ?string
    {
        $value = $request->header('X-Device-Id') ?: $request->input('device_id');

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
