<?php

namespace App\Models\Concerns;

use App\Services\AuditService;
use Illuminate\Support\Str;

/**
 * Writes every create, update and delete of a governance model (settings,
 * feature flags, coupons, banners, delivery pricing) to the audit trail with
 * the acting user, old and new values. Recording at the model means every
 * code path that changes these rows is attributed, not only the admin
 * screens that existed when this was written.
 *
 * A model may list noisy counters in `$auditExclude`; changes touching only
 * those columns are not logged. Values of secret-looking keys are masked.
 *
 * @property list<string> $auditExclude
 */
trait RecordsAuditTrail
{
    public static function bootRecordsAuditTrail(): void
    {
        static::created(function (self $model): void {
            $model->recordAuditTrail('created', [], $model->auditableValues($model->getAttributes()));
        });

        static::updated(function (self $model): void {
            $changes = $model->auditableValues($model->getChanges());

            if ($changes === []) {
                return;
            }

            $old = [];

            foreach (array_keys($changes) as $column) {
                $old[$column] = $model->getRawOriginal($column);
            }

            $model->recordAuditTrail('updated', $model->auditableValues($old), $changes);
        });

        static::deleted(function (self $model): void {
            $model->recordAuditTrail('deleted', $model->auditableValues($model->getAttributes()), [], 'warning');
        });
    }

    /**
     * Audit action prefix, e.g. `app_setting` for `app_setting.updated`.
     */
    public function auditTrailName(): string
    {
        return Str::snake(class_basename($this));
    }

    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     */
    protected function recordAuditTrail(string $event, array $old, array $new, string $level = 'info'): void
    {
        $label = $this->getAttribute('key') ?? $this->getAttribute('code') ?? $this->getAttribute('title') ?? $this->getAttribute('name');

        app(AuditService::class)->log(
            action: $this->auditTrailName().'.'.$event,
            entityType: static::class,
            entityId: $this->getKey(),
            oldValues: $old,
            newValues: $new,
            description: Str::headline(class_basename($this)).($label !== null ? " [{$label}]" : '')." {$event}",
            level: $level,
        );
    }

    /**
     * Drop timestamps and excluded counters, and mask secret-looking values.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    protected function auditableValues(array $values): array
    {
        $exclude = [
            ...($this->auditExclude ?? []),
            $this->getCreatedAtColumn(),
            $this->getUpdatedAtColumn(),
        ];

        $values = array_diff_key($values, array_flip(array_filter($exclude)));

        if ($this->auditValueIsSecret() && array_key_exists('value', $values) && filled($values['value'])) {
            $values['value'] = '[redacted]';
        }

        return $values;
    }

    /**
     * Key/value settings whose key names a credential keep their value out of
     * the audit trail; the change itself is still recorded.
     */
    protected function auditValueIsSecret(): bool
    {
        $key = strtolower((string) ($this->getAttribute('key') ?? ''));

        return $key !== '' && Str::contains($key, [
            'secret', 'password', 'passwd', 'token', 'api_key', 'apikey', 'auth_key', 'authkey',
            'private_key', 'webhook_key', 'credential', 'server_key', 'access_key', 'salt',
        ]);
    }
}
