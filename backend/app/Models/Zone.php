<?php

namespace App\Models;

use App\Models\Concerns\RecordsAuditTrail;
use App\Services\Geography\DistrictBackfillService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Zone extends Model
{
    use HasFactory, RecordsAuditTrail;

    /**
     * Set by the admin zone form when the request carried a district pick,
     * so the saving hook keeps it instead of re-mapping the city text. Not a
     * column.
     */
    public bool $districtPicked = false;

    /**
     * Create, edit, enable/disable and delete are written to the audit trail
     * (`zone.created` / `zone.updated` / `zone.deleted`). The editor stamp
     * alone is not a change worth an entry.
     *
     * @var list<string>
     */
    protected array $auditExclude = ['updated_by'];

    protected $fillable = [
        'name',
        'code',
        'description',
        'country',
        'state',
        'city',
        'state_id',
        'district_id',
        'type',
        'food_enabled',
        'grocery_enabled',
        'ride_enabled',
        'default_food_commission_percent',
        'default_grocery_commission_percent',
        'priority',
        'center_latitude',
        'center_longitude',
        'radius_km',
        'food_partner_search_radius_km',
        'grocery_partner_search_radius_km',
        'ride_driver_search_radius_km',
        'polygon',
        'allow_cross_zone_food_delivery',
        'allow_cross_zone_grocery_delivery',
        'allow_ride_drop_outside_zone',
        'is_active',
        'meta',
        'weather_mode',
        'weather_eta_buffer_minutes',
        'weather_message',
        'weather_updated_at',
        'weather_updated_by',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'center_latitude' => 'decimal:7',
            'center_longitude' => 'decimal:7',
            'radius_km' => 'decimal:2',
            'food_partner_search_radius_km' => 'decimal:2',
            'grocery_partner_search_radius_km' => 'decimal:2',
            'ride_driver_search_radius_km' => 'decimal:2',
            'food_enabled' => 'boolean',
            'grocery_enabled' => 'boolean',
            'ride_enabled' => 'boolean',
            'default_food_commission_percent' => 'decimal:2',
            'default_grocery_commission_percent' => 'decimal:2',
            'priority' => 'integer',
            'allow_cross_zone_food_delivery' => 'boolean',
            'allow_cross_zone_grocery_delivery' => 'boolean',
            'allow_ride_drop_outside_zone' => 'boolean',
            'polygon' => 'array',
            'is_active' => 'boolean',
            'meta' => 'array',
            'weather_eta_buffer_minutes' => 'integer',
            'weather_updated_at' => 'datetime',
        ];
    }

    /**
     * Keep the zone linked to a State/District. A picked district sets the
     * state; otherwise the typed state/city text is mapped to a district.
     * Moving a zone to another district moves its vendors and outlets too.
     */
    protected static function booted(): void
    {
        static::saving(function (Zone $zone): void {
            // A district picked in the admin form is authoritative.
            if ($zone->district_id && ($zone->districtPicked || $zone->isDirty('district_id'))) {
                $zone->state_id = District::query()->whereKey($zone->district_id)->value('state_id') ?? $zone->state_id;
                $zone->districtPicked = false;

                return;
            }

            $zone->districtPicked = false;

            // Otherwise map the typed state/city text: always while the zone
            // has no district, and again whenever that text is corrected, so
            // a wrong guess is never stuck on the zone.
            $textChanged = $zone->isDirty(['state', 'city']);
            if (! $zone->district_id ? ($textChanged || $zone->isDirty(['name', 'code']) || ! $zone->exists) : $textChanged) {
                $geography = app(DistrictBackfillService::class)->resolve($zone->state, $zone->city, $zone->name, $zone->country ?: 'IN', $zone->code);

                if ($geography['district_id'] !== null || ! $zone->district_id) {
                    $zone->state_id = $geography['state_id'] ?? $zone->state_id;
                    $zone->district_id = $geography['district_id'];
                }
            }
        });

        static::updated(function (Zone $zone): void {
            if ($zone->wasChanged(['state_id', 'district_id'])) {
                app(DistrictBackfillService::class)->propagateZone($zone->id, $zone->state_id, $zone->district_id);
            }
        });
    }

    public function stateRecord(): BelongsTo
    {
        return $this->belongsTo(State::class, 'state_id');
    }

    public function district(): BelongsTo
    {
        return $this->belongsTo(District::class);
    }

    /**
     * Normalised, GeoJSON-order [longitude, latitude] tuples for the boundary.
     * Returns an empty array when no polygon has been drawn.
     *
     * @return array<int, array{longitude: float, latitude: float}>
     */
    public function getBoundaryAttribute(): array
    {
        $polygon = $this->polygon;

        if (! is_array($polygon) || count($polygon) < 3) {
            return [];
        }

        return array_map(function (array $point): array {
            if (array_key_exists('longitude', $point) && array_key_exists('latitude', $point)) {
                return [
                    'longitude' => (float) $point['longitude'],
                    'latitude' => (float) $point['latitude'],
                ];
            }

            // Accept [lat, lng] / [latitude, longitude] tuples authored by the
            // map editor and normalise them into GeoJSON [lng, lat] order.
            if (is_numeric($point[0] ?? null) && is_numeric($point[1] ?? null)) {
                return [
                    'longitude' => (float) $point[1],
                    'latitude' => (float) $point[0],
                ];
            }

            return [
                'longitude' => (float) ($point['lng'] ?? $point['lon'] ?? 0),
                'latitude' => (float) ($point['lat'] ?? 0),
            ];
        }, array_values($polygon));
    }

    /**
     * Per-zone delivery pricing rows. Every active zone needs one complete row
     * for Food, Grocery Instant and Grocery Scheduled; a missing row is a setup
     * error, not a global fallback.
     */
    public function deliveryConfigs(): HasMany
    {
        return $this->hasMany(ZoneDeliveryConfig::class);
    }

    /**
     * Temporary admin pauses of a service in this zone (active and past).
     */
    public function serviceClosures(): HasMany
    {
        return $this->hasMany(ZoneServiceClosure::class);
    }

    public function serviceEnabled(string $service): bool
    {
        return match ($service) {
            'food' => (bool) $this->food_enabled,
            'grocery' => (bool) $this->grocery_enabled,
            'ride' => (bool) $this->ride_enabled,
            default => false,
        };
    }

    public function searchRadiusKm(?string $service = null): ?float
    {
        $radius = match ($service) {
            'food' => $this->food_partner_search_radius_km,
            'grocery' => $this->grocery_partner_search_radius_km,
            'ride' => $this->ride_driver_search_radius_km,
            default => null,
        };

        if ($radius !== null) {
            return (float) $radius;
        }

        return $this->radius_km !== null ? (float) $this->radius_km : null;
    }
}
