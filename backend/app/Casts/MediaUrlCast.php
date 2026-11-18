<?php

namespace App\Casts;

use App\Support\MediaUrl;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * Reads image/video columns through {@see MediaUrl::resolve()} so stored
 * `/storage/...` references always point at the current APP_URL. Writes are
 * stored unchanged.
 *
 * @implements CastsAttributes<string|null, string|null>
 */
class MediaUrlCast implements CastsAttributes
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : MediaUrl::resolve((string) $value);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        return $value;
    }
}
