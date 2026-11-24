<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\BaseController;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Models\Vendor;
use App\Services\AuditService;
use App\Services\WalletService;
use App\Services\WeeklyOperatingHours;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Admin management of dark stores.
 *
 * A dark store is a grocery vendor (with one grocery store outlet) flagged
 * `is_dark_store`. It is created approved by an admin, which also controls its
 * location, hours and open status. The vendor row is owned by a credential-less
 * system account (so `users.vendor` keeps its one-owner invariant and admin
 * impersonation still works); the people actually running it are staff users
 * with the `dark_store_staff` role linked through `vendor_users`.
 */
class DarkStoreController extends BaseController
{
    public const STAFF_ROLE = 'dark_store_staff';

    public function __construct(
        private WalletService $walletService,
        private AuditService $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = Vendor::query()
            ->where('is_dark_store', true)
            ->with(['stores', 'zone:id,name', 'state:id,name', 'district:id,name'])
            ->inGeography($request->query('state_id'), $request->query('district_id'), $request->query('zone_id'))
            ->withCount([
                'staff',
                'orders as active_orders_count' => fn ($q) => $q->whereNotIn('status', ['DELIVERED', 'CANCELLED']),
            ]);

        if ($search = $request->query('search')) {
            $query->where('business_name', 'like', "%{$search}%");
        }

        $page = $query->latest()->paginate(min(max($request->integer('per_page', 20), 1), 100));

        return $this->success(
            collect($page->items())->map(fn (Vendor $vendor) => $this->shape($vendor))->all(),
            'Dark stores retrieved',
            200,
            ['pagination' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ]]
        );
    }

    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), $this->rules(creating: true));
        WeeklyOperatingHours::afterValidation($validator);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $data = $validator->validated();

        $vendor = DB::transaction(function () use ($data, $request) {
            $owner = User::create([
                'name' => $data['name'].' (Dark Store)',
                'user_type' => 'vendor',
                'is_active' => true,
                'is_verified' => true,
            ]);

            if ($vendorRole = Role::where('slug', 'vendor')->first()) {
                $owner->roles()->syncWithoutDetaching([$vendorRole->id]);
            }

            $this->walletService->ensureWallet($owner, 'vendor');

            $vendor = Vendor::create([
                'user_id' => $owner->id,
                'business_name' => $data['name'],
                'vendor_type' => 'grocery',
                'owner_name' => $data['manager_name'] ?? 'Platform',
                'email' => $data['email'] ?? null,
                'phone' => $data['phone'],
                'address' => $data['address'],
                'latitude' => $data['latitude'],
                'longitude' => $data['longitude'],
                'zone_id' => $data['zone_id'] ?? null,
                'commission_rate' => $data['commission_rate'] ?? 0,
                'status' => 'approved',
                'approved_at' => now(),
                'is_active' => true,
                'is_dark_store' => true,
            ]);

            $store = $vendor->ensureOutlet();
            $store?->update($this->storeAttributes($data) + ['is_dark_store' => true]);

            $this->audit->log('DARK_STORE_CREATED', Vendor::class, $vendor->id,
                newValues: ['name' => $vendor->business_name], actor: $request->user());

            return $vendor;
        });

        return $this->success($this->shape($this->loadDetail($vendor)), 'Dark store created', 201);
    }

    public function show(int $id): JsonResponse
    {
        $vendor = $this->findDarkStore($id);
        if (! $vendor) {
            return $this->error('Dark store not found', null, 404);
        }

        return $this->success($this->shape($this->loadDetail($vendor)));
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $vendor = $this->findDarkStore($id);
        if (! $vendor) {
            return $this->error('Dark store not found', null, 404);
        }

        $validator = Validator::make($request->all(), $this->rules(creating: false));
        WeeklyOperatingHours::afterValidation($validator);
        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $data = $validator->validated();

        DB::transaction(function () use ($vendor, $data, $request) {
            $vendorAttributes = array_filter([
                'business_name' => $data['name'] ?? null,
                'owner_name' => $data['manager_name'] ?? null,
                'email' => $data['email'] ?? null,
                'phone' => $data['phone'] ?? null,
                'address' => $data['address'] ?? null,
                'latitude' => $data['latitude'] ?? null,
                'longitude' => $data['longitude'] ?? null,
                'zone_id' => $data['zone_id'] ?? null,
                'commission_rate' => $data['commission_rate'] ?? null,
            ], fn ($value) => $value !== null);

            if (array_key_exists('is_active', $data)) {
                $vendorAttributes['is_active'] = (bool) $data['is_active'];
                $vendorAttributes['status'] = $data['is_active'] ? 'approved' : 'suspended';
            }

            $vendor->update($vendorAttributes);

            $store = $vendor->stores()->first() ?? $vendor->ensureOutlet();
            $storeAttributes = $this->storeAttributes($data, $store);
            if (isset($data['name'])) {
                $storeAttributes['name'] = $data['name'];
            }
            if (array_key_exists('is_active', $data) && ! $data['is_active']) {
                $storeAttributes['is_open'] = false;
            }
            $store?->update($storeAttributes + ['is_dark_store' => true]);

            $this->audit->log('DARK_STORE_UPDATED', Vendor::class, $vendor->id,
                newValues: $data, actor: $request->user());
        });

        return $this->success($this->shape($this->loadDetail($vendor->fresh())), 'Dark store updated');
    }

    /**
     * A dark store with order history is deactivated (orders and settlements
     * reference it); one that never took an order is removed outright.
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $vendor = $this->findDarkStore($id);
        if (! $vendor) {
            return $this->error('Dark store not found', null, 404);
        }

        DB::transaction(function () use ($vendor, $request) {
            foreach ($vendor->staff()->get() as $staff) {
                $this->detachStaff($vendor, $staff);
            }

            if ($vendor->orders()->exists()) {
                $vendor->update(['is_active' => false, 'status' => 'suspended']);
                $vendor->stores()->update(['is_open' => false]);
                $outcome = 'deactivated';
            } else {
                $owner = $vendor->user;
                $vendor->stores()->forceDelete();
                $vendor->delete();
                $owner?->tokens()->delete();
                $owner?->delete();
                $outcome = 'deleted';
            }

            $this->audit->log('DARK_STORE_REMOVED', Vendor::class, $vendor->id,
                description: "Dark store {$outcome}", level: 'warning', actor: $request->user());
        });

        return $this->success(null, 'Dark store removed');
    }

    public function staff(int $id): JsonResponse
    {
        $vendor = $this->findDarkStore($id);
        if (! $vendor) {
            return $this->error('Dark store not found', null, 404);
        }

        return $this->success($vendor->staff()->get()->map(fn (User $user) => $this->staffShape($user))->all());
    }

    public function addStaff(Request $request, int $id): JsonResponse
    {
        $vendor = $this->findDarkStore($id);
        if (! $vendor) {
            return $this->error('Dark store not found', null, 404);
        }

        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'phone' => ['required', 'string', 'max:20', Rule::unique('users', 'phone')],
            'email' => ['nullable', 'email', 'max:255', Rule::unique('users', 'email')],
            'password' => 'nullable|string|min:8|max:255',
        ], [
            'phone.unique' => 'An account with this phone number already exists.',
            'email.unique' => 'An account with this email already exists.',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $data = $validator->validated();

        $user = DB::transaction(function () use ($vendor, $data, $request) {
            $user = User::create([
                'name' => $data['name'],
                'phone' => $data['phone'],
                'email' => $data['email'] ?? null,
                'password' => isset($data['password']) ? Hash::make($data['password']) : null,
                'user_type' => 'vendor',
                'is_active' => true,
                'is_verified' => true,
            ]);

            $role = Role::firstOrCreate(['slug' => self::STAFF_ROLE], ['name' => 'Dark Store Staff', 'is_system' => true]);
            $user->roles()->syncWithoutDetaching([$role->id]);

            $vendor->staff()->attach($user->id, ['role' => 'staff']);

            $this->audit->log('DARK_STORE_STAFF_ADDED', Vendor::class, $vendor->id,
                newValues: ['user_id' => $user->id], actor: $request->user());

            return $user;
        });

        return $this->success($this->staffShape($user), 'Staff member added', 201);
    }

    public function removeStaff(Request $request, int $id, int $userId): JsonResponse
    {
        $vendor = $this->findDarkStore($id);
        if (! $vendor) {
            return $this->error('Dark store not found', null, 404);
        }

        $user = $vendor->staff()->whereKey($userId)->first();
        if (! $user) {
            return $this->error('Staff member not found for this dark store', null, 404);
        }

        DB::transaction(function () use ($vendor, $user, $request) {
            $this->detachStaff($vendor, $user);

            $this->audit->log('DARK_STORE_STAFF_REMOVED', Vendor::class, $vendor->id,
                oldValues: ['user_id' => $user->id], actor: $request->user());
        });

        return $this->success(null, 'Staff member removed');
    }

    /**
     * Unlink a staff member and end their sessions. The staff role is dropped
     * once they no longer operate any store.
     */
    private function detachStaff(Vendor $vendor, User $user): void
    {
        $vendor->staff()->detach($user->id);
        $user->tokens()->delete();

        if (! $user->staffVendors()->exists()) {
            $roleId = Role::where('slug', self::STAFF_ROLE)->value('id');
            if ($roleId) {
                $user->roles()->detach($roleId);
            }
        }
    }

    private function findDarkStore(int $id): ?Vendor
    {
        return Vendor::where('is_dark_store', true)->find($id);
    }

    private function loadDetail(Vendor $vendor): Vendor
    {
        return $vendor->load(['stores', 'zone:id,name', 'state:id,name', 'district:id,name', 'staff'])
            ->loadCount([
                'staff',
                'orders as active_orders_count' => fn ($q) => $q->whereNotIn('status', ['DELIVERED', 'CANCELLED']),
            ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'name' => "{$required}|string|max:255",
            'phone' => "{$required}|string|max:20",
            'email' => 'sometimes|nullable|email|max:255',
            'manager_name' => 'sometimes|nullable|string|max:255',
            'address' => "{$required}|string|max:500",
            'latitude' => "{$required}|numeric|between:-90,90",
            'longitude' => "{$required}|numeric|between:-180,180",
            'zone_id' => 'sometimes|nullable|integer|exists:zones,id',
            'commission_rate' => 'sometimes|numeric|between:0,100',
            'is_open' => 'sometimes|boolean',
            'is_active' => 'sometimes|boolean',
            'opens_at' => 'sometimes|nullable|date_format:H:i',
            'closes_at' => 'sometimes|nullable|date_format:H:i',
            // Weekly hours with up to three slots a day (split shifts), the
            // same shape the vendor panel saves; afterValidation() checks
            // each open day has a slot and that slots do not overlap.
            ...WeeklyOperatingHours::rules(),
            'hours' => 'sometimes|array|min:1|max:7',
            'hours.*.day' => 'required_with:hours|integer|between:0,6|distinct',
            'min_order_amount' => 'sometimes|numeric|min:0',
            'delivery_fee' => 'sometimes|numeric|min:0',
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function storeAttributes(array $data, ?Store $store = null): array
    {
        $attributes = [];

        foreach (['address', 'latitude', 'longitude', 'phone', 'min_order_amount', 'delivery_fee'] as $field) {
            if (array_key_exists($field, $data)) {
                $attributes[$field] = $data[$field];
            }
        }

        $window = array_intersect_key($data, array_flip(['opens_at', 'closes_at']));
        if (array_key_exists('hours', $data)) {
            // The weekly schedule is authoritative; the legacy single window
            // follows its first open day so older readers stay in step.
            $attributes += WeeklyOperatingHours::legacyWindow(WeeklyOperatingHours::normalizeList($data['hours'])) + $window;
        } else {
            // Without new weekly hours, a changed single window must reach the
            // saved weekly schedule, which is what ordering actually uses.
            $attributes += WeeklyOperatingHours::legacyWindowUpdate($store, $window);
        }

        if (array_key_exists('is_open', $data)) {
            $attributes['is_open'] = (bool) $data['is_open'];
        }

        if (array_key_exists('hours', $data)) {
            $attributes['opening_hours'] = WeeklyOperatingHours::normalizeList($data['hours']);
        }

        return $attributes;
    }

    /**
     * @return array<string, mixed>
     */
    private function shape(Vendor $vendor): array
    {
        /** @var Store|null $store */
        $store = $vendor->stores->first();

        return [
            'id' => $vendor->id,
            'name' => $vendor->business_name,
            'phone' => $vendor->phone,
            'email' => $vendor->email,
            'manager_name' => $vendor->owner_name,
            'address' => $vendor->address,
            'latitude' => $vendor->latitude,
            'longitude' => $vendor->longitude,
            'zone' => $vendor->zone ? ['id' => $vendor->zone->id, 'name' => $vendor->zone->name] : null,
            'state_id' => $vendor->state_id,
            'district_id' => $vendor->district_id,
            'state' => $vendor->state ? ['id' => $vendor->state->id, 'name' => $vendor->state->name] : null,
            'district' => $vendor->district ? ['id' => $vendor->district->id, 'name' => $vendor->district->name] : null,
            'status' => $vendor->status,
            'is_active' => (bool) $vendor->is_active,
            'is_dark_store' => true,
            'commission_rate' => $vendor->commission_rate,
            'store' => $store ? [
                'id' => $store->id,
                'name' => $store->name,
                'is_open' => (bool) $store->is_open,
                'opens_at' => $store->opens_at,
                'closes_at' => $store->closes_at,
                'hours' => WeeklyOperatingHours::forOutlet($store),
            ] : null,
            'staff_count' => (int) ($vendor->staff_count ?? 0),
            'active_orders_count' => (int) ($vendor->active_orders_count ?? 0),
            'staff' => $vendor->relationLoaded('staff')
                ? $vendor->staff->map(fn (User $user) => $this->staffShape($user))->all()
                : null,
            'created_at' => $vendor->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function staffShape(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'phone' => $user->phone,
            'email' => $user->email,
            'is_active' => (bool) $user->is_active,
        ];
    }
}
