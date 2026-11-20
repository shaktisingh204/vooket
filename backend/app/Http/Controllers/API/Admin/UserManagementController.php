<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\BaseController;
use App\Http\Middleware\EnsureAdminAccess;
use App\Models\CustomerAccountEvent;
use App\Models\Order;
use App\Models\PushToken;
use App\Models\Ride;
use App\Models\Role;
use App\Models\User;
use App\Services\AuditService;
use App\Services\CustomerAccountHistoryService;
use App\Services\CustomerLevelService;
use App\Services\WalletService;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class UserManagementController extends BaseController
{
    public function __construct(
        private WalletService $walletService,
        private AuditService $auditService,
        private CustomerAccountHistoryService $customerHistory,
        private CustomerLevelService $customerLevels,
    ) {}

    public function index(Request $request)
    {
        $query = User::with([
            'roles',
            'vendor:id,user_id,business_name,vendor_type,status',
            'wallets' => fn ($q) => $q->where('wallet_type', 'customer'),
        ])
            ->withCount(['orders', 'rides']);
        $this->customerLevels->withLevelAggregates($query);

        if ($search = $request->query('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%");
            });
        }

        if ($type = $request->query('user_type')) {
            $query->where('user_type', $type);
        }

        if ($role = $request->query('role')) {
            $query->whereHas('roles', fn ($q) => $q->where('slug', $role));
        }

        foreach (['cod' => 'cod_enabled', 'online' => 'online_enabled'] as $param => $column) {
            $permission = $request->query($param);
            if ($permission === 'enabled' || $permission === 'disabled') {
                $query->where($column, $permission === 'enabled');
            }
        }

        if ($status = $request->query('status')) {
            if ($status === 'banned') {
                $query->whereNotNull('banned_at');
            } elseif ($status === 'inactive') {
                $query->where('is_active', false);
            } else {
                $query->where('is_active', true)->whereNull('banned_at');
            }
        }

        $users = $query->latest()->paginate($request->integer('per_page', 20));

        $items = collect($users->items())->map(function (User $user) {
            $user->forceFill(CustomerManagementController::customerColumns($user, $this->customerLevels));
            $user->unsetRelation('wallets');

            return $user;
        })->all();

        return $this->success($items, 'Users retrieved', 200, [
            'pagination' => [
                'current_page' => $users->currentPage(),
                'last_page' => $users->lastPage(),
                'per_page' => $users->perPage(),
                'total' => $users->total(),
            ],
        ]);
    }

    public function show(Request $request, int $id)
    {
        $user = User::with(['roles', 'wallet', 'driver', 'deliveryPartner', 'vendor', 'addresses'])
            ->withCount(['orders', 'rides'])
            ->find($id);

        if (! $user) {
            return $this->error('User not found', null, 404);
        }

        $recentOrders = Order::where('user_id', $user->id)
            ->latest()
            ->limit(20)
            ->get(['id', 'order_number', 'order_type', 'status', 'payment_status', 'total_amount', 'created_at']);

        $recentRides = Ride::where('user_id', $user->id)
            ->latest()
            ->limit(20)
            ->get(['id', 'ride_number', 'status', 'pickup_address', 'destination_address', 'estimated_fare', 'final_fare', 'created_at']);

        $user->setAttribute('recent_orders', $recentOrders);
        $user->setAttribute('recent_rides', $recentRides);
        $user->setAttribute('summary', [
            'orders_count' => Order::where('user_id', $user->id)->count(),
            'delivered_orders' => Order::where('user_id', $user->id)->whereIn('status', ['DELIVERED', 'delivered'])->count(),
            'cancelled_orders' => Order::where('user_id', $user->id)->whereIn('status', ['CANCELLED', 'cancelled'])->count(),
            'total_spent' => round((float) Order::where('user_id', $user->id)->whereIn('payment_status', ['PAID', 'paid'])->sum('total_amount'), 2),
            'rides_count' => Ride::where('user_id', $user->id)->count(),
            'completed_rides' => Ride::where('user_id', $user->id)->where('status', Ride::STATUS_COMPLETED)->count(),
            'ride_spend' => round((float) Ride::where('user_id', $user->id)->where('status', Ride::STATUS_COMPLETED)->sum('final_fare'), 2),
            'wallet_balance' => (float) ($user->wallet?->balance ?? 0),
        ]);
        foreach (CustomerManagementController::customerColumns($user, $this->customerLevels) as $key => $value) {
            $user->setAttribute($key, $value);
        }
        // Choices for the "pin a level" dialog: an admin with users.update
        // may not hold settings.view, which the tier settings endpoint needs.
        $user->setAttribute('customer_level_options', $this->customerLevels->tiers()
            ->map(fn ($tier) => ['slug' => $tier->slug, 'name' => $tier->name])
            ->values()
            ->all());

        return $this->success($user);
    }

    public function updateStatus(Request $request, int $id)
    {
        $validator = Validator::make($request->all(), [
            'action' => 'required|in:activate,ban',
            'ban_reason' => 'nullable|string|max:255',
            'reason' => 'nullable|string|max:500',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $user = User::find($id);
        if (! $user) {
            return $this->error('User not found', null, 404);
        }

        if ((int) $user->id === (int) $request->user()->id) {
            return $this->error('You cannot change your own account status', null, 422);
        }

        if ($user->hasRole('super_admin') && ! $request->user()->hasRole('super_admin')) {
            return $this->error('You do not have permission to perform this action.', null, 403);
        }

        $old = $user->only(['is_active', 'banned_at', 'ban_reason']);
        $action = $request->input('action');
        if ($action === 'activate') {
            $user->update([
                'is_active' => true,
                'banned_at' => null,
                'ban_reason' => null,
            ]);
        } else {
            $user->update([
                'is_active' => false,
                'banned_at' => now(),
                'ban_reason' => $request->input('ban_reason') ?: 'Banned by admin',
            ]);
            $user->tokens()->delete();
            // Stop pushes to the banned account's devices.
            PushToken::query()->where('user_id', $user->id)->whereNull('disabled_at')->update(['disabled_at' => now()]);
        }

        $this->customerHistory->record(
            $user,
            $action === 'ban' ? CustomerAccountEvent::EVENT_BANNED : CustomerAccountEvent::EVENT_ACTIVATED,
            $request->user(),
            $action === 'ban' ? $user->ban_reason : ($request->input('reason') ?: 'Account activated by admin'),
            $old,
            $user->only(['is_active', 'banned_at', 'ban_reason']),
        );

        $this->auditService->log(
            $action === 'ban' ? 'user_banned' : 'user_activated',
            User::class,
            $user->id,
            $old,
            $user->only(['is_active', 'banned_at', 'ban_reason']),
            $action === 'ban' ? 'User banned by admin' : 'User activated by admin',
            $action === 'ban' ? 'warning' : 'info',
        );

        return $this->success($user->fresh(), 'User status updated');
    }

    public function assignRole(Request $request, int $id)
    {
        if (! $request->user()?->hasRole(EnsureAdminAccess::SUPER_ADMIN_ROLE)) {
            return $this->error('Only a super admin can change user roles.', null, 403);
        }

        $validator = Validator::make($request->all(), [
            'role' => 'required|exists:roles,id',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $user = User::find($id);
        if (! $user) {
            return $this->error('User not found', null, 404);
        }

        $roleId = (int) $request->input('role');
        $alreadyHad = $user->roles()->whereKey($roleId)->exists();
        $user->roles()->syncWithoutDetaching([$roleId]);
        $roleSlug = Role::find($roleId)?->slug;

        if (! $alreadyHad) {
            $this->customerHistory->record(
                $user,
                CustomerAccountEvent::EVENT_ROLE_ASSIGNED,
                $request->user(),
                $request->input('reason') ?: 'Role assigned by admin',
                [],
                ['role' => $roleSlug],
            );
        }

        $this->auditService->log(
            'role_assigned',
            User::class,
            $user->id,
            [],
            ['role_id' => $roleId, 'role' => Role::find($roleId)?->slug],
            'Role assigned by admin',
            'warning',
        );

        return $this->success($user->fresh('roles'), 'Role assigned');
    }

    public function removeRole(Request $request, int $id, int $roleId)
    {
        if (! $request->user()?->hasRole(EnsureAdminAccess::SUPER_ADMIN_ROLE)) {
            return $this->error('Only a super admin can change user roles.', null, 403);
        }

        $user = User::find($id);
        if (! $user) {
            return $this->error('User not found', null, 404);
        }

        $roleSlug = Role::find($roleId)?->slug;
        $removed = $user->roles()->detach($roleId);

        if ($removed > 0) {
            $this->customerHistory->record(
                $user,
                CustomerAccountEvent::EVENT_ROLE_REMOVED,
                $request->user(),
                $request->input('reason') ?: 'Role removed by admin',
                ['role' => $roleSlug],
                [],
            );
        }

        $this->auditService->log(
            'role_removed',
            User::class,
            $user->id,
            ['role_id' => $roleId, 'role' => Role::find($roleId)?->slug],
            [],
            'Role removed by admin',
            'warning',
        );

        return $this->success($user->fresh('roles'), 'Role removed');
    }

    public function wallet(Request $request, int $id)
    {
        $validator = Validator::make($request->all(), [
            'wallet_type' => 'required|in:customer,vendor,driver,delivery_partner',
            'amount' => 'required|numeric|not_in:0',
            'type' => 'required|in:credit,debit',
            'note' => 'sometimes|string|max:255',
            'idempotency_key' => 'sometimes|string|max:120',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $user = User::find($id);
        if (! $user) {
            return $this->error('User not found', null, 404);
        }

        $type = $request->input('type');

        try {
            $transaction = $this->walletService->adjust(
                $user,
                $request->input('wallet_type'),
                Money::fromMajor($request->input('amount')),
                $type,
                $request->input('note') ?? 'Admin adjustment',
                $request->user(),
                $request->input('note'),
                $request->input('idempotency_key') ?: null,
            );

            $wallet = $this->walletService->ensureWallet($user, $request->input('wallet_type'));

            // A replayed idempotency key returns the original transaction;
            // the history already holds that adjustment.
            if ($request->input('wallet_type') === 'customer' && $transaction->wasRecentlyCreated) {
                $this->customerHistory->record(
                    $user,
                    CustomerAccountEvent::EVENT_WALLET_ADJUSTED,
                    $request->user(),
                    $request->input('note') ?? 'Admin adjustment',
                    [],
                    ['type' => $type, 'amount' => (float) $transaction->amount, 'balance_after' => (float) $transaction->balance_after],
                    ['wallet_transaction_id' => $transaction->id],
                );
            }

            return $this->success($wallet->fresh(), 'Wallet adjusted');
        } catch (\Exception $e) {
            return $this->error($this->safeMessage($e), null, 400);
        }
    }
}
