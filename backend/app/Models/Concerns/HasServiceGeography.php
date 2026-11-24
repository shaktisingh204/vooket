<?php

namespace App\Models\Concerns;

use App\Models\District;
use App\Models\State;
use App\Models\Zone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * State -> District -> Zone location for vendors, restaurants and stores.
 *
 * The zone is the source of truth: whenever `zone_id` changes, `state_id` and
 * `district_id` are copied from the zone, so lists can be filtered by any of
 * the three levels without joining through zones.
 */
trait HasServiceGeography
{
    protected static function bootHasServiceGeography(): void
    {
        static::saving(function (Model $model): void {
            if ($model->isDirty('zone_id') && $model->zone_id) {
                $zone = Zone::query()->find($model->zone_id, ['id', 'state_id', 'district_id']);

                if ($zone && ($zone->state_id || $zone->district_id)) {
                    $model->state_id = $zone->state_id;
                    $model->district_id = $zone->district_id;
                }
            }

            if ($model->isDirty('district_id') && $model->district_id && ! $model->isDirty('state_id')) {
                $model->state_id = District::query()->whereKey($model->district_id)->value('state_id') ?? $model->state_id;
            }
        });
    }

    public function state(): BelongsTo
    {
        return $this->belongsTo(State::class);
    }

    public function district(): BelongsTo
    {
        return $this->belongsTo(District::class);
    }

    /**
     * Narrow a query to a State, District and/or Zone. Empty values are
     * ignored so the cascading admin filters can be sent as-is.
     */
    public function scopeInGeography(Builder $query, mixed $stateId = null, mixed $districtId = null, mixed $zoneId = null): Builder
    {
        $table = $this->getTable();

        return $query
            ->when(filled($stateId), fn (Builder $q) => $q->where("{$table}.state_id", (int) $stateId))
            ->when(filled($districtId), fn (Builder $q) => $q->where("{$table}.district_id", (int) $districtId))
            ->when(filled($zoneId), fn (Builder $q) => $q->where("{$table}.zone_id", (int) $zoneId));
    }

    /**
     * The geography columns to copy onto a new outlet.
     *
     * @return array{zone_id: int|null, state_id: int|null, district_id: int|null}
     */
    public function geographyAttributes(): array
    {
        return [
            'zone_id' => $this->zone_id,
            'state_id' => $this->state_id,
            'district_id' => $this->district_id,
        ];
    }
}
