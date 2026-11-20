<?php

namespace App\Models;

use App\Exceptions\ImmutableRecordException;
use Illuminate\Database\Eloquent\Model;

/**
 * One entry of a customer's account history (admin "History" tab).
 *
 * Rows are append-only: who changed the account (admin/staff name snapshot,
 * "System", or the customer themselves in the app), why, when, and the
 * before/after values. Written only through
 * App\Services\CustomerAccountHistoryService.
 */
class CustomerAccountEvent extends Model
{
    public const UPDATED_AT = null;

    public const ACTOR_ADMIN = 'admin';

    public const ACTOR_SYSTEM = 'system';

    /** The customer changed their own account in the app. */
    public const ACTOR_CUSTOMER = 'customer';

    public const EVENT_PAYMENT_PERMISSION_CHANGED = 'payment_permission_changed';

    public const EVENT_BANNED = 'account_banned';

    public const EVENT_ACTIVATED = 'account_activated';

    public const EVENT_PROFILE_UPDATED = 'profile_updated';

    public const EVENT_WALLET_ADJUSTED = 'wallet_adjusted';

    public const EVENT_LEVEL_OVERRIDDEN = 'level_overridden';

    public const EVENT_PASSWORD_RESET_SENT = 'password_reset_sent';

    public const EVENT_TEMPORARY_PASSWORD_SET = 'temporary_password_set';

    public const EVENT_ROLE_ASSIGNED = 'role_assigned';

    public const EVENT_ROLE_REMOVED = 'role_removed';

    public const EVENT_PHONE_CHANGED = 'phone_changed';

    public const EVENT_EMAIL_CHANGED = 'email_changed';

    public const EVENT_AVATAR_CHANGED = 'avatar_changed';

    public const EVENT_ACCOUNT_DELETED = 'account_deleted';

    protected $fillable = [
        'user_id',
        'event',
        'actor_type',
        'actor_id',
        'actor_name',
        'actor_role',
        'reason',
        'old_values',
        'new_values',
        'meta',
    ];

    protected function casts(): array
    {
        return [
            'old_values' => 'array',
            'new_values' => 'array',
            'meta' => 'array',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $event) {
            throw ImmutableRecordException::forUpdate(self::class, array_keys($event->getDirty()));
        });

        static::deleting(function () {
            throw ImmutableRecordException::forDelete(self::class);
        });
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function actor()
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
