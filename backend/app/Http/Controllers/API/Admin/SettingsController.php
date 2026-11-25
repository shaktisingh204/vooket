<?php

namespace App\Http\Controllers\API\Admin;

use App\Exceptions\VehicleRegistrationConflictException;
use App\Http\Controllers\API\BaseController;
use App\Models\AppSetting;
use App\Models\DeliveryFeeRule;
use App\Models\DeliveryPartner;
use App\Models\DeliveryPartnerEarning;
use App\Models\Driver;
use App\Models\DriverEarning;
use App\Models\FeatureFlag;
use App\Models\Order;
use App\Models\Ride;
use App\Models\VehicleDocument;
use App\Models\VehicleType;
use App\Models\Zone;
use App\Services\AuditService;
use App\Services\DeliveryPartnerRankService;
use App\Services\DriverRankService;
use App\Services\DriverVehicleService;
use App\Services\PartnerPersonalDetailsService;
use App\Services\Pricing\DeliveryDistanceRuleService;
use App\Services\Pricing\GroceryDeliveryConfigService;
use App\Services\Pricing\PlatformMarkupService;
use App\Services\Pricing\PricingOptionsService;
use App\Services\RideService;
use App\Support\MealTimes;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

class SettingsController extends BaseController
{
    // ============ APP SETTINGS ============

    public function appSettings(Request $request)
    {
        $query = AppSetting::editable()->orderBy('group')->orderBy('sort_order');

        if ($group = $request->query('group')) {
            $query->where('group', $group);
        }

        $settings = $query->get();

        return $this->success($settings);
    }

    public function appSettingGroups()
    {
        $groups = AppSetting::select('group')->distinct()->orderBy('group')->pluck('group');

        return $this->success($groups);
    }

    public function updateAppSetting(Request $request, int $id)
    {
        $setting = AppSetting::find($id);
        if (! $setting) {
            return $this->error('Setting not found', null, 404);
        }

        if (in_array($setting->key, AppSetting::RETIRED_KEYS, true)) {
            return $this->error('This setting is no longer configurable', null, 410);
        }

        // The Scheduled Delivery keys are declared as a constant list next to the
        // resolver that reads them, so a new scheduled field cannot be added
        // without also getting validation. The GST percentage is excluded because
        // it is a percentage and is capped below.
        $scheduledNumericKeys = array_values(array_diff(
            array_merge(
                GroceryDeliveryConfigService::CHARGEABLE_KEYS,
                GroceryDeliveryConfigService::CHARGEABLE_ADMIN_KEYS,
                GroceryDeliveryConfigService::CHARGEABLE_EXTRA_KEYS,
                GroceryDeliveryConfigService::FREE_KEYS,
            ),
            ['grocery_scheduled_delivery_gst_percent']
        ));

        $valueRules = match (true) {
            $setting->key === GroceryDeliveryConfigService::TYPE_KEY => 'present|in:free,chargeable',
            in_array($setting->key, $scheduledNumericKeys, true) => 'present|nullable|numeric|min:0',
            default => match ($setting->key) {
                'delivery_gst_percent',
                'food_delivery_gst_percent',
                'grocery_delivery_gst_percent',
                'grocery_scheduled_delivery_gst_percent' => 'present|nullable|numeric|min:0|max:100',
                'delivery_fee_per_km',
                'free_delivery_above',
                'food_delivery_fee_per_km',
                'food_delivery_fee_paid_by_admin_per_km',
                'food_free_delivery_above',
                'food_free_delivery_km',
                'food_partner_free_distance_earning',
                'food_delivery_packaging_charge',
                'food_delivery_handling_fee',
                'grocery_delivery_fee_per_km',
                'grocery_delivery_fee_paid_by_admin_per_km',
                'grocery_free_delivery_above',
                'grocery_free_delivery_km',
                'grocery_partner_free_distance_earning',
                'food_partner_base_fee',
                'food_delivery_partner_fee_per_km',
                DeliveryDistanceRuleService::MAX_DISTANCE_KEY,
                DeliveryDistanceRuleService::EXTRA_AFTER_KEY,
                DeliveryDistanceRuleService::EXTRA_FEE_KEY,
                DeliveryDistanceRuleService::COD_MAX_DISTANCE_KEY => 'present|nullable|numeric|min:0',
                'vendor_min_wallet_balance' => 'present|nullable|numeric|min:0|max:'.config('vendor_payout.max_min_wallet_balance', 1000000),
                'partner_min_wallet_balance' => 'present|nullable|numeric|min:0|max:'.config('partner_payout.max_min_wallet_balance', 1000000),
                // Automatic COD rule (CodCancellationRuleService); 0 = off.
                'cod_disable_after_cancellations' => 'required|integer|min:0|max:50',
                // New-order ring in the vendor panel / app (VendorOrderAlertSettings).
                'vendor_new_order_ring_minutes' => 'required|integer|min:1|max:30',
                // Breakfast / lunch / snacks / dinner windows (MealTimes).
                MealTimes::SETTING_KEY => 'required',
                // Vendor pricing markup (PlatformMarkupService): a rate the
                // resolver could not use must never be stored.
                'markup_percent' => 'required|numeric|min:0|max:'.PlatformMarkupService::MAX_RATE.'|decimal:0,2',
                // Pricing options (PricingOptionsService).
                PricingOptionsService::WEATHER_GST_KEY => 'required|boolean',
                PricingOptionsService::GOLD_ORDER_KEY => 'required|string|in:'.implode(',', PricingOptionsService::GOLD_ORDER_OPTIONS),
                'food_markup_percent',
                'grocery_markup_percent' => 'present|nullable|numeric|min:0|max:'.PlatformMarkupService::MAX_RATE.'|decimal:0,2',
                default => 'present|nullable',
            },
        };

        $validator = Validator::make($request->all(), [
            'value' => $valueRules,
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        // Meal windows drive the customer time-of-day rail: only a complete,
        // non-overlapping set of HH:MM windows is ever stored.
        if ($setting->key === MealTimes::SETTING_KEY) {
            [$windows, $errors] = MealTimes::parseWindows($request->input('value'));

            if ($errors !== []) {
                return $this->error('Validation failed', ['value' => $errors], 422);
            }

            $request->merge(['value' => json_encode($windows)]);
        }

        $previousValue = $setting->value;
        $setting->update(['value' => $this->normalizeValue($request->input('value'), $setting->type)]);

        // The automatic COD rule threshold decides which customers lose cash
        // on delivery, so every change to it is on the audit trail.
        if ($setting->key === 'cod_disable_after_cancellations' && (string) $previousValue !== (string) $setting->value) {
            app(AuditService::class)->log(
                'cod_cancellation_threshold_changed',
                AppSetting::class,
                $setting->id,
                ['value' => $previousValue],
                ['value' => $setting->value],
                'Automatic COD cancellation threshold changed',
                'warning',
            );
        }

        // Pricing options change how bills are totalled, so every change is
        // on the audit trail.
        if ($setting->group === PricingOptionsService::GROUP && (string) $previousValue !== (string) $setting->value) {
            app(AuditService::class)->log(
                'pricing.options_updated',
                AppSetting::class,
                $setting->id,
                [$setting->key => $previousValue],
                [$setting->key => $setting->value],
                'Pricing option changed: '.($setting->label ?: $setting->key),
                'warning',
            );
        }

        // Markup settings move every customer price, so a change made here
        // is audited exactly like one made on the pricing page.
        if ($setting->group === PlatformMarkupService::GROUP && (string) $previousValue !== (string) $setting->value) {
            app(AuditService::class)->log(
                'pricing.markup.settings_updated',
                AppSetting::class,
                $setting->id,
                [$setting->key => $previousValue],
                [$setting->key => $setting->value],
                'Platform markup setting changed from the settings editor',
                'warning',
            );

            // Automatic: the existing catalogue follows the new markup at once.
            if ($setting->key !== 'markup_stack_commission') {
                app(PlatformMarkupService::class)->applyToCatalogue('settings_editor');
            }
        }

        return $this->success($setting->fresh(), 'Setting updated');
    }

    protected function normalizeValue($value, string $type)
    {
        return match ($type) {
            'boolean' => filter_var($value, FILTER_VALIDATE_BOOL) ? '1' : '0',
            'json' => is_string($value) ? $value : json_encode($value),
            'array' => is_string($value) ? $value : json_encode($value),
            'number' => (string) $value,
            default => (string) $value,
        };
    }

    // ============ PLATFORM LOGO ============

    /**
     * Upload a new platform logo and persist it to the `platform_logo` app
     * setting in one authenticated call. The previous stored file is deleted
     * only after the new file has been saved, so a failed upload can never lose
     * an existing logo. SVG is intentionally rejected — it can carry scripted
     * content and is not safely supported.
     */
    public function uploadLogo(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'logo' => 'required|image|mimes:png,jpg,jpeg,webp|max:2048',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $setting = AppSetting::firstOrCreate(
            ['key' => 'platform_logo'],
            [
                'group' => 'general',
                'label' => 'Platform Logo',
                'help_text' => 'Square PNG, JPG or WebP logo (max 2MB). Shown across the customer apps.',
                'value' => null,
                'type' => 'string',
                'is_public' => true,
                'sort_order' => 2,
            ]
        );

        try {
            $path = $request->file('logo')->store('branding', 'public');
            $url = $this->publicStorageUrl($path);

            // Keep the old file pinned until the new logo is safely on disk.
            $this->deleteStoredLogo($setting->value);

            $setting->update(['value' => $url]);

            return $this->success($setting->fresh(), 'Logo uploaded');
        } catch (\Exception $e) {
            return $this->serverError($e);
        }
    }

    /**
     * Remove the platform logo: delete the stored file and clear the setting.
     */
    public function removeLogo()
    {
        $setting = AppSetting::firstOrCreate(
            ['key' => 'platform_logo'],
            [
                'group' => 'general',
                'label' => 'Platform Logo',
                'help_text' => 'Square PNG, JPG or WebP logo (max 2MB). Shown across the customer apps.',
                'value' => null,
                'type' => 'string',
                'is_public' => true,
                'sort_order' => 2,
            ]
        );

        $this->deleteStoredLogo($setting->value);
        $setting->update(['value' => null]);

        return $this->success($setting->fresh(), 'Logo removed');
    }

    /**
     * Resolve a public-disk storage path into an absolute, publicly reachable URL.
     */
    public function publicStorageUrl(string $path): string
    {
        return rtrim(config('app.url'), '/').'/storage/'.$path;
    }

    /**
     * Delete the file backing a stored logo value (a public storage URL or a
     * bare `branding/...` path) if it still exists, swallowing the missing case.
     */
    protected function deleteStoredLogo(?string $value): void
    {
        if (blank($value)) {
            return;
        }

        $prefix = rtrim(config('app.url'), '/').'/storage/';

        if (str_starts_with($value, $prefix)) {
            $path = substr($value, strlen($prefix));
        } elseif (str_starts_with($value, 'storage/')) {
            $path = substr($value, strlen('storage/'));
        } elseif (str_starts_with($value, 'branding/')) {
            $path = $value;
        } else {
            return;
        }

        if (Storage::disk('public')->exists($path)) {
            Storage::disk('public')->delete($path);
        }
    }

    // ============ FEATURE FLAGS ============

    public function featureFlags(Request $request)
    {
        return $this->success(FeatureFlag::orderBy('name')->get());
    }

    public function toggleFeatureFlag(Request $request, int $id)
    {
        $flag = FeatureFlag::find($id);
        if (! $flag) {
            return $this->error('Feature flag not found', null, 404);
        }

        $flag->update(['enabled' => ! $flag->enabled]);

        return $this->success($flag->fresh(), 'Feature flag updated');
    }

    // ============ MARKETPLACE CONFIG ============

    public function zones(Request $request)
    {
        $query = Zone::query();

        if ($search = $request->query('search')) {
            $query->where('name', 'like', "%{$search}%");
        }

        return $this->success($query->latest()->paginate($request->integer('per_page', 50)));
    }

    public function vehicleTypes(Request $request)
    {
        return $this->success(VehicleType::orderBy('sort_order')->get());
    }

    public function deliveryFeeRules(Request $request)
    {
        return $this->success(DeliveryFeeRule::orderBy('service')->get());
    }

    public function toggleDeliveryFeeRule(Request $request, int $id)
    {
        $rule = DeliveryFeeRule::find($id);
        if (! $rule) {
            return $this->error('Rule not found', null, 404);
        }

        $rule->update(['is_active' => ! $rule->is_active]);

        return $this->success($rule->fresh(), 'Rule updated');
    }

    // ============ DRIVERS ============

    public function drivers(Request $request)
    {
        $query = Driver::with(['user:id,name,email,phone,country_code,avatar,password', ...PartnerPersonalDetailsService::profilePhotoRelation()]);

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }
        if ($search = $request->query('search')) {
            $driverId = PartnerPersonalDetailsService::idFromSearch((string) $search, PartnerPersonalDetailsService::DRIVER_ID_PREFIX);
            $query->where(function ($q) use ($search, $driverId) {
                $q->where('vehicle_number', 'like', "%{$search}%")
                    ->orWhereHas('user', fn ($u) => $u->where('name', 'like', "%{$search}%")->orWhere('phone', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%"));
                if ($driverId !== null) {
                    $q->orWhere('id', $driverId);
                }
            });
        }

        $drivers = $query->latest()->paginate($request->integer('per_page', 20));

        // The list only needs the licence number and the personal details
        // card; bank and KYC data stay on the detail view.
        $personalDetails = app(PartnerPersonalDetailsService::class);
        $ranks = app(DriverRankService::class)->rankMany($drivers->getCollection());
        $drivers->getCollection()->each(function (Driver $driver) use ($personalDetails, $ranks) {
            $driver->makeVisible('license_number');
            $driver->setAttribute('personal_details', $personalDetails->forPartner($driver));
            $driver->setAttribute('rank', $ranks[$driver->id] ?? null);
            $driver->unsetRelation('vehicleDocuments');
        });

        return $this->success($drivers);
    }

    public function driverDetail(int $id)
    {
        $driver = Driver::with([
            'user:id,name,email,phone,country_code,avatar,password,created_at,is_verified',
            'vehicleType:id,name,code',
            'vehicles:id,driver_id,vehicle_type_id,make,model,color,year,registration_number,status',
        ])->find($id);

        if (! $driver) {
            return $this->error('Driver not found', null, 404);
        }

        $documents = VehicleDocument::where('driver_id', $driver->id)
            ->orWhereIn('vehicle_id', $driver->vehicles->pluck('id'))
            ->get();
        $driver->setAttribute('documents', $documents);

        $earnings = DriverEarning::where('driver_id', $driver->id);
        $driver->setAttribute('recent_rides', Ride::where('driver_id', $driver->id)
            ->latest()
            ->limit(20)
            ->get(['id', 'ride_number', 'status', 'pickup_address', 'destination_address', 'distance_km', 'final_fare', 'estimated_fare', 'created_at']));
        $driver->setAttribute('earnings_summary', [
            'total_earnings' => round((float) (clone $earnings)->sum('earning_amount'), 2),
            'pending_earnings' => round((float) (clone $earnings)->where('status', 'pending')->sum('earning_amount'), 2),
            'paid_earnings' => round((float) (clone $earnings)->where('status', 'paid')->sum('earning_amount'), 2),
            'commission_paid' => round((float) (clone $earnings)->sum('commission_amount'), 2),
            'last_7_days' => round((float) (clone $earnings)->where('created_at', '>=', now()->subDays(7))->sum('earning_amount'), 2),
            'completed_rides' => Ride::where('driver_id', $driver->id)->where('status', Ride::STATUS_COMPLETED)->count(),
            'cancelled_rides' => Ride::where('driver_id', $driver->id)->where('status', Ride::STATUS_CANCELLED)->count(),
        ]);
        $driver->setAttribute('personal_details', app(PartnerPersonalDetailsService::class)->forPartner($driver));
        $rankService = app(DriverRankService::class);
        $driver->setAttribute('rank', $rankService->rankOf($driver));
        $driver->setAttribute('rank_options', $rankService->tiers()->map(fn ($tier) => ['slug' => $tier->slug, 'name' => $tier->name])->values());

        return $this->success($driver->revealSensitive());
    }

    public function updateDriver(Request $request, int $id)
    {
        $validator = Validator::make($request->all(), [
            'status' => 'required_without_all:is_verified,is_online|in:online,offline,on_trip,approved,pending,rejected,suspended',
            'is_verified' => 'sometimes|boolean',
            'is_online' => 'sometimes|boolean',
            'rejection_reason' => 'required_if:status,rejected|nullable|string|max:500',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $driver = Driver::find($id);
        if (! $driver) {
            return $this->error('Driver not found', null, 404);
        }

        $data = $this->normalisePartnerUpdate($validator->validated(), 'on_trip');

        if (($data['status'] ?? null) === 'approved') {
            $data['rejection_reason'] = null;
            $data['reviewed_at'] = now();
            $data['is_verified'] = true;
        }

        if (($data['is_verified'] ?? false) === true) {
            $data['verified_at'] = $driver->verified_at ?? now();
        }

        $old = $driver->only(array_keys($data));
        $driver->update($data);
        $this->auditPartnerUpdate($driver, $old, $data);

        return $this->success($driver->fresh('user:id,name,email,phone'), 'Driver updated');
    }

    /**
     * Admin correction of a driver's vehicle (type, number, model, colour).
     * The flat profile fields and the driver's primary Vehicle row are kept
     * in step through DriverVehicleService, a registration owned by another
     * driver is refused, and every change is written to the audit log.
     */
    public function updateDriverVehicle(Request $request, int $id)
    {
        $validator = Validator::make($request->all(), [
            'vehicle_type_id' => 'sometimes|integer|exists:vehicle_types,id',
            'vehicle_number' => 'sometimes|string|max:20',
            'vehicle_model' => 'sometimes|nullable|string|max:100',
            'vehicle_color' => 'sometimes|nullable|string|max:50',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $data = $validator->validated();
        if ($data === []) {
            return $this->error('Validation failed', ['vehicle' => ['Send at least one vehicle field to change.']], 422);
        }

        $driver = Driver::find($id);
        if (! $driver) {
            return $this->error('Driver not found', null, 404);
        }

        if (array_key_exists('vehicle_number', $data)) {
            $data['vehicle_number'] = DriverVehicleService::normalizeRegistration($data['vehicle_number']);
            if ($data['vehicle_number'] === '') {
                return $this->error('Validation failed', ['vehicle_number' => ['The vehicle number is required.']], 422);
            }
        }

        $vehicleTypeChanged = array_key_exists('vehicle_type_id', $data)
            && (int) $data['vehicle_type_id'] !== (int) $driver->vehicle_type_id;

        if ($vehicleTypeChanged && ($driver->is_busy || Ride::where('driver_id', $driver->id)->whereIn('status', RideService::DRIVER_ACTIVE_STATUSES)->exists())) {
            $message = 'The driver must finish the current ride before the vehicle type can change.';

            return $this->error($message, ['vehicle_type_id' => [$message]], 409);
        }

        $old = $driver->only(array_keys($data));
        $changes = collect($data)->filter(fn ($value, $key) => (string) ($old[$key] ?? '') !== (string) $value)->all();

        if ($changes === []) {
            return $this->success($driver->fresh(['user:id,name,email,phone', 'vehicleType:id,name,code', 'vehicles']), 'No vehicle changes');
        }

        try {
            DB::transaction(function () use ($driver, $changes) {
                $driver->update($changes);
                app(DriverVehicleService::class)->syncFromDriver($driver, failOnConflict: true);
            });
        } catch (VehicleRegistrationConflictException $e) {
            return $this->error('Validation failed', ['vehicle_number' => [$e->getMessage()]], 422);
        }

        app(AuditService::class)->log(
            'driver_vehicle_updated',
            Driver::class,
            $driver->id,
            array_intersect_key($old, $changes),
            $changes,
            'Driver vehicle information updated by admin',
        );

        return $this->success($driver->fresh(['user:id,name,email,phone', 'vehicleType:id,name,code', 'vehicles']), 'Vehicle updated');
    }

    // ============ DELIVERY PARTNERS ============

    public function deliveryPartners(Request $request)
    {
        $query = DeliveryPartner::with('user:id,name,email,phone,country_code,avatar,password');

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }
        if ($service = $request->query('service_type')) {
            $query->servingService($service);
        }
        if ($search = $request->query('search')) {
            $partnerId = PartnerPersonalDetailsService::idFromSearch((string) $search, PartnerPersonalDetailsService::DELIVERY_PARTNER_ID_PREFIX);
            $query->where(function ($q) use ($search, $partnerId) {
                $q->where('vehicle_number', 'like', "%{$search}%")
                    ->orWhereHas('user', fn ($u) => $u->where('name', 'like', "%{$search}%")->orWhere('phone', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%"));
                if ($partnerId !== null) {
                    $q->orWhere('id', $partnerId);
                }
            });
        }

        $partners = $query->latest()->paginate($request->integer('per_page', 20));

        // The list only needs the licence number and the personal details
        // card; bank and KYC data stay on the detail view.
        $personalDetails = app(PartnerPersonalDetailsService::class);
        $ranks = app(DeliveryPartnerRankService::class)->rankMany($partners->getCollection());
        $partners->getCollection()->each(function (DeliveryPartner $partner) use ($personalDetails, $ranks) {
            $partner->makeVisible('license_number');
            $partner->setAttribute('personal_details', $personalDetails->forPartner($partner));
            $partner->setAttribute('rank', $ranks[$partner->id] ?? null);
        });

        return $this->success($partners);
    }

    public function deliveryPartnerDetail(int $id)
    {
        $partner = DeliveryPartner::with([
            'user:id,name,email,phone,country_code,avatar,password,created_at',
        ])->find($id);

        if (! $partner) {
            return $this->error('Delivery partner not found', null, 404);
        }

        $earnings = DeliveryPartnerEarning::where('delivery_partner_id', $partner->id);
        $deliveries = Order::where('delivery_partner_id', $partner->id);

        $partner->setAttribute('recent_deliveries', (clone $deliveries)
            ->latest()
            ->limit(20)
            ->get(['id', 'order_number', 'order_type', 'status', 'total_amount', 'delivery_fee', 'created_at']));
        $partner->setAttribute('earnings_summary', [
            'total_earnings' => round((float) (clone $earnings)->sum('amount'), 2),
            'pending_earnings' => round((float) (clone $earnings)->where('status', 'pending')->sum('amount'), 2),
            'paid_earnings' => round((float) (clone $earnings)->where('status', 'paid')->sum('amount'), 2),
            'last_7_days' => round((float) (clone $earnings)->where('created_at', '>=', now()->subDays(7))->sum('amount'), 2),
            'delivered_orders' => (clone $deliveries)->whereIn('status', ['DELIVERED', 'delivered'])->count(),
            'total_orders' => (clone $deliveries)->count(),
        ]);
        $partner->setAttribute('personal_details', app(PartnerPersonalDetailsService::class)->forPartner($partner));
        $rankService = app(DeliveryPartnerRankService::class);
        $partner->setAttribute('rank', $rankService->rankOf($partner));
        $partner->setAttribute('rank_options', $rankService->tiers()->map(fn ($tier) => ['slug' => $tier->slug, 'name' => $tier->name])->values());

        return $this->success($partner->revealSensitive());
    }

    public function updateDeliveryPartner(Request $request, int $id)
    {
        $validator = Validator::make($request->all(), [
            'status' => 'required_without_all:is_online,service_type,service_types|in:online,offline,on_delivery,approved,pending,rejected,suspended',
            'service_type' => 'sometimes|in:food,grocery',
            'service_types' => 'sometimes|array|min:1',
            'service_types.*' => 'in:food,grocery',
            'is_online' => 'sometimes|boolean',
            'rejection_reason' => 'required_if:status,rejected|nullable|string|max:500',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $partner = DeliveryPartner::find($id);
        if (! $partner) {
            return $this->error('Delivery partner not found', null, 404);
        }

        $data = $this->normalisePartnerUpdate($validator->validated(), 'on_delivery');

        if (($data['status'] ?? null) === 'approved') {
            $data['rejection_reason'] = null;
            $data['reviewed_at'] = now();
        }

        $old = $partner->only(array_keys($data));
        $partner->update($data);
        $this->auditPartnerUpdate($partner, $old, $data);

        return $this->success($partner->fresh('user:id,name,email,phone'), 'Delivery partner updated');
    }

    /**
     * Keep approval (`status`) and availability (`is_online`) separate.
     *
     * Legacy clients still send availability values (online/offline/on_trip)
     * in `status`; those only toggle `is_online` and never overwrite the
     * approval state. Rejected / suspended / pending accounts go offline.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalisePartnerUpdate(array $data, string $busyStatus): array
    {
        $status = $data['status'] ?? null;

        if (in_array($status, ['online', 'offline', $busyStatus], true)) {
            $data['is_online'] = $status !== 'offline';
            unset($data['status']);
        }

        if (in_array($data['status'] ?? null, ['rejected', 'suspended', 'pending'], true)) {
            $data['is_online'] = false;
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     */
    private function auditPartnerUpdate(Driver|DeliveryPartner $partner, array $old, array $new): void
    {
        $status = $new['status'] ?? null;
        $action = match ($status) {
            'approved' => 'partner_approved',
            'rejected' => 'partner_rejected',
            'suspended' => 'partner_suspended',
            default => array_key_exists('is_verified', $new) ? 'partner_verified' : 'partner_updated',
        };

        app(AuditService::class)->log(
            $action,
            $partner::class,
            $partner->id,
            collect($old)->map(fn ($value) => $value instanceof \DateTimeInterface ? $value->format(DATE_ATOM) : $value)->all(),
            collect($new)->except(['reviewed_at', 'verified_at'])->all(),
            class_basename($partner).' '.str_replace('partner_', '', $action).' by admin',
            in_array($status, ['rejected', 'suspended'], true) ? 'warning' : 'info',
        );
    }
}
