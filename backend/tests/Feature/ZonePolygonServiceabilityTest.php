<?php

namespace Tests\Feature;

use App\Models\Zone;
use App\Services\Maps\ZoneService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The admin map editor saves a polygon on the zone; serviceability must
 * resolve inside the polygon as serviceable, and outside as not.
 *
 * This locks the point-in-polygon branch of {@see ZoneService::contains()}
 * so the radius fallback cannot silently take over for a zone that actually
 * has a drawn boundary.
 */
class ZonePolygonServiceabilityTest extends TestCase
{
    use RefreshDatabase;

    /** Approximate centre of a square polygon drawn around Jaipur. */
    private const CENTER_LAT = 26.9124;

    private const CENTER_LNG = 75.7873;

    private function zone(): Zone
    {
        // A ~0.05 degree square around the centre point (~5 km side at this
        // latitude): small enough to have a nearby "outside" point, big
        // enough to clear the service's area sanity check.
        return Zone::create([
            'name' => 'Jaipur Polygon Zone',
            'code' => 'JAI-'.Str::upper(Str::random(6)),
            'type' => 'multi',
            'country' => 'IN',
            'food_enabled' => true,
            'grocery_enabled' => true,
            'ride_enabled' => true,
            'priority' => 10,
            // No radius on purpose — the point-in-polygon branch must be the
            // only reason "inside" resolves.
            'center_latitude' => self::CENTER_LAT,
            'center_longitude' => self::CENTER_LNG,
            'radius_km' => null,
            'is_active' => true,
            'polygon' => [
                ['lat' => self::CENTER_LAT - 0.05, 'lng' => self::CENTER_LNG - 0.05],
                ['lat' => self::CENTER_LAT - 0.05, 'lng' => self::CENTER_LNG + 0.05],
                ['lat' => self::CENTER_LAT + 0.05, 'lng' => self::CENTER_LNG + 0.05],
                ['lat' => self::CENTER_LAT + 0.05, 'lng' => self::CENTER_LNG - 0.05],
            ],
        ]);
    }

    public function test_point_inside_saved_polygon_is_serviceable(): void
    {
        $this->zone();

        $result = app(ZoneService::class)->isServiceable(
            self::CENTER_LAT,
            self::CENTER_LNG,
            ZoneService::SERVICE_FOOD,
        );

        $this->assertTrue($result['serviceable']);
        $this->assertNotNull($result['zone']);
        $this->assertSame('Jaipur Polygon Zone', $result['zone']['name']);
    }

    public function test_point_outside_saved_polygon_is_not_serviceable(): void
    {
        $this->zone();

        // Well outside the ~0.05 degree square (Bangalore).
        $result = app(ZoneService::class)->isServiceable(
            12.9716,
            77.5946,
            ZoneService::SERVICE_FOOD,
        );

        $this->assertFalse($result['serviceable']);
        $this->assertSame(ZoneService::REASON_OUTSIDE_SERVICE_AREA, $result['reason']);
    }

    public function test_polygon_point_in_polygon_helper_matches_inside_outside(): void
    {
        $zone = $this->zone();
        $service = app(ZoneService::class);

        $boundary = $zone->boundary;

        $this->assertTrue($service->pointInPolygon(self::CENTER_LAT, self::CENTER_LNG, $boundary));
        $this->assertFalse($service->pointInPolygon(self::CENTER_LAT + 1, self::CENTER_LNG + 1, $boundary));
    }
}
