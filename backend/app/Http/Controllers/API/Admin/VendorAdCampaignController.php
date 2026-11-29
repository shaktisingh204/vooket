<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\BaseController;
use App\Models\VendorAdCampaign;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * R4-4: review the ad-campaign submissions vendors file through
 * vendor-web `Grow`. Admin can approve, reject, pause or resume.
 */
class VendorAdCampaignController extends BaseController
{
    public function index(Request $request): JsonResponse
    {
        $query = VendorAdCampaign::query()->with('vendor')->latest();
        if ($status = $request->string('status')->toString()) {
            $query->where('status', $status);
        }

        return $this->success([
            'campaigns' => $query->paginate((int) $request->integer('per_page', 25)),
        ]);
    }

    public function review(Request $request, int $campaign): JsonResponse
    {
        $model = VendorAdCampaign::find($campaign);
        if (! $model) {
            return $this->error('Campaign not found', null, 404);
        }

        $data = Validator::make($request->all(), [
            'action' => 'required|in:approve,reject,pause,resume,complete',
        ])->validate();

        $actor = $request->user();

        switch ($data['action']) {
            case 'approve':
                $model->update([
                    'status' => VendorAdCampaign::STATUS_ACTIVE,
                    'approved_at' => now(),
                    'approved_by' => $actor?->id,
                ]);
                break;
            case 'reject':
                $model->update(['status' => VendorAdCampaign::STATUS_REJECTED]);
                break;
            case 'pause':
                $model->update(['status' => VendorAdCampaign::STATUS_PAUSED]);
                break;
            case 'resume':
                $model->update(['status' => VendorAdCampaign::STATUS_ACTIVE]);
                break;
            case 'complete':
                $model->update(['status' => VendorAdCampaign::STATUS_COMPLETED]);
                break;
        }

        return $this->success(['campaign' => $model->fresh('vendor')]);
    }
}
