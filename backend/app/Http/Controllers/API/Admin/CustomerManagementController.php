<?php

namespace App\Http\Controllers\API\Admin;

use App\Exceptions\PasswordResetUnavailableException;
use App\Http\Controllers\API\BaseController;
use App\Http\Middleware\EnsureAdminAccess;
use App\Models\CustomerAccountEvent;
use App\Models\User;
use App\Services\AuditService;
use App\Services\CustomerAccountHistoryService;
use App\Services\CustomerLevelService;
use App\Services\CustomerPaymentPermissionService;
use App\Services\PasswordResetService;
use App\Services\Staff\StaffDirectory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * Admin customer account controls: payment permissions, rank/level, profile
 * edits, password actions and the customer account history.
 *
 * Every change requires a reason and is written to the customer account
 * history (who, why, when) and to the audit log. Passwords are never read or
 * returned; the only password output is a freshly generated temporary
 * password, shown once to the admin who set it.
 */
class CustomerManagementController extends BaseController
{
    public function __construct(
        private CustomerAccountHistoryService $history,
        private CustomerPaymentPermissionService $paymentPermissions,
        private CustomerLevelService $levels,
        private PasswordResetService $passwordReset,
        private AuditService $audit,
    ) {}

    public function history(Request $request, int $id): JsonResponse
    {
        $customer = User::find($id);
        if (! $customer) {
            return $this->error('User not found', null, 404);
        }

        $event = $request->query('event');
        $page = $this->history->history(
            $customer,
            $request->integer('per_page', 20),
            is_string($event) && $event !== '' ? $event : null,
        );

        // Staff ID and mobile of the admin who made each change, so the owner
        // can see exactly who changed what.
        $actors = app(StaffDirectory::class)->actorIdentities(
            collect($page->items())->where('actor_type', CustomerAccountEvent::ACTOR_ADMIN)->pluck('actor_id')
        );
        $items = collect($page->items())->map(function (CustomerAccountEvent $event) use ($actors): array {
            $actor = $event->actor_type === CustomerAccountEvent::ACTOR_ADMIN && $event->actor_id
                ? ($actors[$event->actor_id] ?? null)
                : null;

            return $event->toArray() + [
                'actor_staff_code' => $actor['staff_code'] ?? null,
                'actor_phone' => $actor['phone'] ?? null,
                'actor_designation' => $actor['designation'] ?? null,
            ];
        })->values();

        return $this->success($items, 'Customer history retrieved', 200, [
            'pagination' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function updatePaymentPermissions(Request $request, int $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'cod_enabled' => 'required_without:online_enabled|boolean',
            'online_enabled' => 'required_without:cod_enabled|boolean',
            'reason' => 'required|string|min:5|max:500',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        [$customer, $denied] = $this->resolveCustomer($request, $id);
        if ($denied) {
            return $denied;
        }

        $result = $this->paymentPermissions->changeByAdmin(
            $customer,
            $request->only(['cod_enabled', 'online_enabled']),
            $request->user(),
            (string) $request->input('reason'),
        );

        if (! $result['changed']) {
            return $this->error('Payment permissions already have these values.', null, 422);
        }

        return $this->success([
            'user_id' => $customer->id,
            'cod_enabled' => $result['user']->codEnabled(),
            'online_enabled' => $result['user']->onlinePaymentEnabled(),
            'event' => $result['event'],
        ], 'Payment permissions updated');
    }

    public function updateLevel(Request $request, int $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'level' => ['present', 'nullable', 'string', Rule::exists('customer_level_tiers', 'slug')],
            'reason' => 'required|string|min:5|max:500',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        [$customer, $denied] = $this->resolveCustomer($request, $id);
        if ($denied) {
            return $denied;
        }

        try {
            $this->levels->override($customer, $request->input('level'), $request->user(), (string) $request->input('reason'));
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), null, 422);
        }

        return $this->success($this->levels->levelOf($customer->fresh()), 'Customer level updated');
    }

    public function updateProfile(Request $request, int $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            // Email and phone are sign-in identities: they change only through
            // the customer's own verified flows, never from the admin panel.
            'email' => 'prohibited',
            'phone' => 'prohibited',
            'reason' => 'required|string|min:5|max:500',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        [$customer, $denied] = $this->resolveCustomer($request, $id, true);
        if ($denied) {
            return $denied;
        }

        $name = trim((string) $request->input('name'));
        if ($name === '' || $name === $customer->name) {
            return $this->error('Nothing to change.', null, 422);
        }

        $old = ['name' => $customer->name];
        $new = ['name' => $name];

        DB::transaction(function () use ($customer, $old, $new, $request) {
            $customer->forceFill($new)->save();

            $this->history->record($customer, CustomerAccountEvent::EVENT_PROFILE_UPDATED, $request->user(), (string) $request->input('reason'), $old, $new);
            $this->audit->log('customer_profile_updated', User::class, $customer->id, $old, $new, (string) $request->input('reason'), 'info', [], $request->user());
        });

        return $this->success($customer->fresh(), 'Customer profile updated');
    }

    public function sendPasswordReset(Request $request, int $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'reason' => 'sometimes|nullable|string|max:500',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        [$customer, $denied] = $this->resolveCustomer($request, $id, true);
        if ($denied) {
            return $denied;
        }

        if (blank($customer->email)) {
            return $this->error('This customer has no email address on file. Set a temporary password instead.', null, 422);
        }

        if (! $customer->isActive()) {
            return $this->error('This account is banned or inactive. Activate it before sending a reset link.', null, 422);
        }

        if (! $customer->usesPasswordAuth()) {
            return $this->error('This customer signs in with phone OTP or Google and has no password to reset.', null, 422);
        }

        try {
            $status = $this->passwordReset->sendResetLinkFor($customer);
        } catch (PasswordResetUnavailableException $e) {
            return $this->error($this->safeMessage($e), null, 503);
        }

        if ($status === Password::RESET_THROTTLED) {
            return $this->error('A reset link was sent recently. Please wait before sending another.', null, 429);
        }

        if ($status !== Password::RESET_LINK_SENT) {
            return $this->error('The reset link could not be sent.', null, 422);
        }

        $reason = $request->input('reason') ?: 'Password reset link sent by admin';
        $this->history->record($customer, CustomerAccountEvent::EVENT_PASSWORD_RESET_SENT, $request->user(), $reason, [], [], ['email' => $customer->email]);
        $this->audit->log('customer_password_reset_sent', User::class, $customer->id, [], [], $reason, 'warning', [], $request->user());

        return $this->success(null, 'Password reset link sent to '.$customer->email);
    }

    public function setTemporaryPassword(Request $request, int $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'reason' => 'required|string|min:5|max:500',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        [$customer, $denied] = $this->resolveCustomer($request, $id, true);
        if ($denied) {
            return $denied;
        }

        // Generated server-side so an admin never chooses a customer's
        // password; it is returned once and only its hash is stored.
        $temporary = Str::password(12, true, true, false);

        DB::transaction(function () use ($customer, $temporary, $request) {
            $customer->forceFill([
                'password' => $temporary,
                'remember_token' => Str::random(60),
            ])->save();

            // Every session signs in again with the new password.
            $customer->tokens()->delete();

            $this->history->record($customer, CustomerAccountEvent::EVENT_TEMPORARY_PASSWORD_SET, $request->user(), (string) $request->input('reason'));
            $this->audit->log('customer_temporary_password_set', User::class, $customer->id, [], [], (string) $request->input('reason'), 'warning', [], $request->user());
        });

        return $this->success(['temporary_password' => $temporary], 'Temporary password set. Share it with the customer securely; it is shown only once.');
    }

    public function levelTiers(): JsonResponse
    {
        return $this->success($this->levels->tiers()->values());
    }

    public function updateLevelTiers(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'tiers' => 'required|array|min:1|max:'.CustomerLevelService::MAX_TIERS,
            'tiers.*.slug' => 'required|string|max:30|regex:/^[a-z0-9_]+$/',
            'tiers.*.name' => 'required|string|max:50',
            'tiers.*.min_completed' => 'required|integer|min:0|max:1000000',
            'tiers.*.min_spend' => 'required|numeric|min:0|max:100000000',
            'tiers.*.benefits' => 'sometimes|nullable|array|max:10',
            'tiers.*.benefits.*' => 'nullable|string|max:120',
            'tiers.*.color' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        try {
            $tiers = $this->levels->replaceTiers(array_values($request->input('tiers')), $request->user());
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), null, 422);
        }

        return $this->success($tiers->values(), 'Customer levels updated');
    }

    /**
     * The target account, or a denial response.
     *
     * Admin and staff accounts are never managed from the customer screens:
     * a granular admin holding users.update must not be able to reset the
     * password of (and so take over) another administrator. Only a super
     * admin may touch an account with an admin role, never their own.
     *
     * @return array{0: User|null, 1: JsonResponse|null}
     */
    private function resolveCustomer(Request $request, int $id, bool $credentialAction = false): array
    {
        $customer = User::find($id);
        if (! $customer) {
            return [null, $this->error('User not found', null, 404)];
        }

        $actor = $request->user();
        if ((int) $customer->id === (int) $actor->id) {
            return [null, $this->error('You cannot change your own account here.', null, 422)];
        }

        $holdsAdminRole = $customer->roles()->get(['roles.slug', 'roles.is_system'])
            ->contains(fn ($role) => EnsureAdminAccess::isAdminRole($role->slug, (bool) $role->is_system));

        if ($holdsAdminRole && ($credentialAction || ! $actor->hasRole(EnsureAdminAccess::SUPER_ADMIN_ROLE))) {
            return [null, $this->error('Admin and staff accounts cannot be changed from customer management.', null, 403)];
        }

        return [$customer, null];
    }

    /**
     * Uploaded avatars are stored as a path on the public disk; Google
     * sign-in avatars are absolute URLs. The admin screens need a URL.
     */
    private static function photoUrl(?string $avatar): ?string
    {
        if (blank($avatar)) {
            return null;
        }

        return Str::startsWith($avatar, ['http://', 'https://'])
            ? $avatar
            : Storage::disk('public')->url($avatar);
    }

    /**
     * Customer-facing columns for the admin list and detail screens.
     *
     * @return array<string, mixed>
     */
    public static function customerColumns(User $customer, CustomerLevelService $levels): array
    {
        $wallet = $customer->relationLoaded('wallets')
            ? $customer->wallets->firstWhere('wallet_type', 'customer')
            : $customer->wallets()->where('wallet_type', 'customer')->first();

        return [
            'customer_id' => $customer->id,
            'profile_photo' => self::photoUrl($customer->avatar),
            'has_password' => $customer->usesPasswordAuth(),
            'cod_enabled' => $customer->codEnabled(),
            'online_enabled' => $customer->onlinePaymentEnabled(),
            'wallet_balance' => round((float) ($wallet?->balance ?? 0), 2),
            'customer_level' => $levels->levelOf($customer),
        ];
    }
}
