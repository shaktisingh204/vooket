<?php

namespace App\Http\Controllers\API\Vendor;

use App\Http\Controllers\API\BaseController;
use App\Models\VendorAdCampaign;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * R4-4: vendor-facing ad-campaign CRUD. The route layer attaches the
 * `vendor.plan` middleware with `plan_feature=ads`, so a vendor without an
 * active subscription (402) — or one whose plan does not unlock ads (403)
 * — never reaches these methods.
 */
class AdCampaignController extends BaseController
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $vendor = method_exists($user, 'currentVendor') ? $user->currentVendor() : ($user->vendor ?? null);

        $campaigns = VendorAdCampaign::query()
            ->when($vendor, fn ($q) => $q->where('vendor_id', $vendor->id))
            ->latest('id')
            ->get();

        return $this->success(['campaigns' => $campaigns]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = Validator::make($request->all(), [
            'type' => 'required|string|in:search_boost,homepage_card,category_spotlight',
            'budget' => 'required|numeric|min:0',
            'cpm' => 'nullable|numeric|min:0',
            'cpc' => 'nullable|numeric|min:0',
            'outlet_id' => 'nullable|integer',
            'starts_at' => 'nullable|date',
            'ends_at' => 'nullable|date|after_or_equal:starts_at',
        ])->validate();

        $user = $request->user();
        $vendor = method_exists($user, 'currentVendor') ? $user->currentVendor() : ($user->vendor ?? null);

        if (! $vendor) {
            return $this->error('Vendor profile missing for the authenticated user.', null, 422);
        }

        $campaign = VendorAdCampaign::create([
            'vendor_id' => $vendor->id,
            'outlet_id' => $data['outlet_id'] ?? null,
            'type' => $data['type'],
            'budget' => $data['budget'],
            'cpm' => $data['cpm'] ?? null,
            'cpc' => $data['cpc'] ?? null,
            'starts_at' => $data['starts_at'] ?? now(),
            'ends_at' => $data['ends_at'] ?? now()->addDays(30),
            'status' => 'pending_review',
        ]);

        return $this->success(['campaign' => $campaign], 'Campaign submitted for review.', 201);
    }
}
