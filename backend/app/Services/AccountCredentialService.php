<?php

namespace App\Services;

use App\Exceptions\AccountCredentialException;
use App\Exceptions\PasswordResetUnavailableException;
use App\Http\Middleware\EnsureAdminAccess;
use App\Models\User;
use App\Services\Mail\MailConfigurationException;
use App\Services\Mail\MailConfigurationService;
use App\Services\Notifications\NotificationDispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

/**
 * Admin-side password management for partner accounts (ride drivers and
 * delivery partners). Passwords are never read or displayed: the admin can
 * only email the stock Laravel reset link or issue a one-time temporary
 * password, which is returned once and never stored in plain text or in the
 * audit trail.
 *
 * Accounts that also hold an admin role are refused so a granular admin with
 * `drivers.update` can never take over another administrator's login.
 */
class AccountCredentialService
{
    public const TEMPORARY_PASSWORD_LENGTH = 12;

    /** Vendor-side roles: their logins reach a vendor's money and bank details. */
    public const VENDOR_ROLES = ['vendor', 'vendor_manager', 'dark_store_staff'];

    public function __construct(
        private MailConfigurationService $mail,
        private AuditService $audit,
        private NotificationDispatcher $notifications,
    ) {}

    /**
     * Email the account a password reset link through Laravel's broker.
     * The audit row is written against the partner record ($entityType/$entityId).
     */
    public function sendResetLink(User $user, string $entityType, int $entityId): void
    {
        $this->assertManageable($user);

        if (blank($user->email)) {
            throw new AccountCredentialException('This account has no email address. Set a temporary password instead.');
        }

        if (! $this->mail->isConfigured()) {
            throw new AccountCredentialException(PasswordResetUnavailableException::MESSAGE, 503);
        }

        try {
            $status = Password::broker()->sendResetLink(['email' => $user->email]);
        } catch (MailConfigurationException) {
            throw new AccountCredentialException(PasswordResetUnavailableException::MESSAGE, 503);
        }

        if ($status === Password::RESET_THROTTLED) {
            throw new AccountCredentialException('A reset link was sent a moment ago. Please wait before sending another.', 429);
        }

        if ($status !== Password::RESET_LINK_SENT) {
            throw new AccountCredentialException('The reset link could not be sent.', 422);
        }

        $this->audit->log(
            'partner_password_reset_link_sent',
            $entityType,
            $entityId,
            [],
            ['user_id' => $user->id, 'email' => $user->email],
            'Password reset link sent by admin',
            'warning',
        );
    }

    /**
     * Replace the password with a random temporary one, sign the account out
     * of every device and return the plain password once to the admin.
     */
    public function setTemporaryPassword(User $user, string $entityType, int $entityId): string
    {
        $this->assertManageable($user);

        $temporaryPassword = Str::password(self::TEMPORARY_PASSWORD_LENGTH, symbols: false);

        DB::transaction(function () use ($user, $temporaryPassword) {
            // The model's `hashed` cast bcrypts the value on assignment.
            $user->forceFill([
                'password' => $temporaryPassword,
                'remember_token' => Str::random(60),
            ])->save();

            $user->tokens()->delete();
        });

        $this->audit->log(
            'partner_temporary_password_set',
            $entityType,
            $entityId,
            [],
            ['user_id' => $user->id, 'sessions_revoked' => true],
            'Temporary password set by admin',
            'warning',
        );

        $this->notifications->notify($user->id, 'account.password_set_by_admin');

        return $temporaryPassword;
    }

    private function assertManageable(User $user): void
    {
        if ($user->trashed() || filled($user->getAttribute('anonymized_at'))) {
            throw new AccountCredentialException('This account has been deleted.');
        }

        $holdsAdminRole = $user->roles()
            ->get(['roles.slug', 'roles.is_system'])
            ->contains(fn ($role) => EnsureAdminAccess::isAdminRole((string) $role->slug, (bool) $role->is_system));

        if ($holdsAdminRole || in_array($user->user_type, ['admin', EnsureAdminAccess::SUPER_ADMIN_ROLE], true)) {
            throw new AccountCredentialException('Passwords of administrator accounts cannot be changed from here.', 403);
        }

        // The same login may also own a restaurant/store (vendor roles). Taking
        // it over would hand the admin the vendor's bank details and payouts,
        // so it needs vendor-management rights, not just rider/partner ones.
        $holdsVendorRole = $user->user_type === 'vendor'
            || $user->roles()->whereIn('roles.slug', self::VENDOR_ROLES)->exists();

        if ($holdsVendorRole && ! $this->actorCanManageVendors()) {
            throw new AccountCredentialException('This account also owns a vendor business. Only an admin who can manage vendors can change its password.', 403);
        }
    }

    private function actorCanManageVendors(): bool
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            return false;
        }

        return $actor->roles()
            ->with('permissions:permissions.id,permissions.slug')
            ->get()
            ->filter(fn ($role) => EnsureAdminAccess::isAdminRole((string) $role->slug, (bool) $role->is_system))
            ->contains(fn ($role) => $role->slug === EnsureAdminAccess::SUPER_ADMIN_ROLE
                || $role->permissions->contains('slug', 'vendors.update'));
    }
}
