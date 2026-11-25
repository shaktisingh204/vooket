<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\ServiceAreaVote;
use App\Models\User;
use App\Models\Zone;
use App\Services\GeocodingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Mockery\MockInterface;
use Tests\TestCase;

class ServiceAreaVoteTest extends TestCase
{
    use RefreshDatabase;

    /** Inside the test zone (Balasore). */
    private const SERVED = ['latitude' => 21.05, 'longitude' => 86.5];

    /** Outside every zone (Bhubaneswar). */
    private const UNSERVED = ['latitude' => 20.2961, 'longitude' => 85.8245];

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        RateLimiter::clear('area-vote');
        $this->makeZone();
    }

    public function test_guest_vote_is_counted_once_per_device_and_area(): void
    {
        $this->getJson($this->countUrl(self::UNSERVED), ['X-Device-Id' => 'device-aaaa-1111'])
            ->assertOk()
            ->assertJsonPath('data.votes', 0)
            ->assertJsonPath('data.has_voted', false)
            ->assertJsonPath('data.is_served', false)
            ->assertJsonPath('data.area.source', 'grid');

        $this->postJson('/api/v1/service-area-votes', self::UNSERVED + ['service' => 'food'], ['X-Device-Id' => 'device-aaaa-1111'])
            ->assertCreated()
            ->assertJsonPath('data.votes', 1)
            ->assertJsonPath('data.has_voted', true)
            ->assertJsonPath('data.already_voted', false);

        // Same device, a few metres away (same area): no second vote.
        $this->postJson('/api/v1/service-area-votes', ['latitude' => 20.2965, 'longitude' => 85.8249], ['X-Device-Id' => 'device-aaaa-1111'])
            ->assertOk()
            ->assertJsonPath('data.votes', 1)
            ->assertJsonPath('data.already_voted', true);

        $this->getJson($this->countUrl(self::UNSERVED), ['X-Device-Id' => 'device-aaaa-1111'])
            ->assertJsonPath('data.votes', 1)
            ->assertJsonPath('data.has_voted', true);

        $vote = ServiceAreaVote::sole();
        $this->assertNull($vote->user_id);
        $this->assertSame('food', $vote->service);
        $this->assertNotSame('device-aaaa-1111', $vote->device_hash);
    }

    public function test_signed_in_customer_votes_once_per_area_and_a_guest_vote_from_their_device_counts(): void
    {
        $customer = User::factory()->create(['user_type' => 'customer']);
        Sanctum::actingAs($customer, ['*']);

        $this->postJson('/api/v1/service-area-votes', self::UNSERVED)->assertCreated()->assertJsonPath('data.votes', 1);
        $this->postJson('/api/v1/service-area-votes', self::UNSERVED, ['X-Device-Id' => 'phone-bbbb-2222'])
            ->assertOk()
            ->assertJsonPath('data.already_voted', true);

        $this->assertSame(1, ServiceAreaVote::where('user_id', $customer->id)->count());

        // Another account on a device that already voted as a guest gets no extra vote.
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/service-area-votes', self::UNSERVED, ['X-Device-Id' => 'shared-cccc-3333'])->assertCreated();
        Sanctum::actingAs(User::factory()->create(['user_type' => 'customer']), ['*']);
        $this->postJson('/api/v1/service-area-votes', self::UNSERVED, ['X-Device-Id' => 'shared-cccc-3333'])
            ->assertOk()
            ->assertJsonPath('data.already_voted', true)
            ->assertJsonPath('data.votes', 2);
    }

    public function test_guest_needs_a_device_id_and_cannot_vote_for_a_served_area(): void
    {
        $this->postJson('/api/v1/service-area-votes', self::UNSERVED)
            ->assertStatus(422)
            ->assertJsonValidationErrors('device_id', 'errors');

        $this->postJson('/api/v1/service-area-votes', self::SERVED + ['service' => 'food'], ['X-Device-Id' => 'device-dddd-4444'])
            ->assertStatus(422)
            ->assertJsonPath('errors.reason.0', 'AREA_ALREADY_SERVED');

        $this->assertSame(0, ServiceAreaVote::count());
    }

    public function test_rotating_device_ids_from_one_network_cannot_inflate_an_area(): void
    {
        foreach (range(1, 3) as $i) {
            $this->postJson('/api/v1/service-area-votes', self::UNSERVED, ['X-Device-Id' => "rotating-device-{$i}"])->assertCreated();
        }

        $this->postJson('/api/v1/service-area-votes', self::UNSERVED, ['X-Device-Id' => 'rotating-device-4'])
            ->assertStatus(429)
            ->assertJsonPath('errors.reason.0', 'AREA_VOTE_NETWORK_LIMIT');

        $this->assertSame(3, ServiceAreaVote::count());
    }

    public function test_vote_endpoint_is_throttled(): void
    {
        $customer = User::factory()->create(['user_type' => 'customer']);
        Sanctum::actingAs($customer, ['*']);

        // 5 requests an hour per account (each to a different area).
        foreach (range(0, 4) as $i) {
            $this->postJson('/api/v1/service-area-votes', ['latitude' => 19.0 + $i, 'longitude' => 84.0])->assertCreated();
        }

        $this->postJson('/api/v1/service-area-votes', ['latitude' => 25.0, 'longitude' => 84.0])->assertStatus(429);
        $this->assertSame(5, ServiceAreaVote::count());
    }

    public function test_area_is_named_by_reverse_geocoded_pincode_when_the_maps_integration_resolves_it(): void
    {
        $this->mock(GeocodingService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('reverse')->andReturn([
                'provider' => 'google',
                'postal_code' => '751001',
                'locality' => 'Saheed Nagar',
                'city' => 'Bhubaneswar',
                'state' => 'Odisha',
                'district' => 'Khordha',
            ]);
        });

        $this->postJson('/api/v1/service-area-votes', self::UNSERVED + ['service' => 'grocery'], ['X-Device-Id' => 'device-eeee-5555'])
            ->assertCreated()
            ->assertJsonPath('data.area.key', 'pin:751001')
            ->assertJsonPath('data.area.district', 'Khordha')
            ->assertJsonPath('data.area.pincode', '751001')
            ->assertJsonPath('message', "Thanks! You've voted for Saheed Nagar (751001)");

        $this->assertDatabaseHas('service_area_votes', ['area_key' => 'pin:751001', 'state' => 'Odisha', 'locality' => 'Saheed Nagar']);
    }

    public function test_served_zone_geometry_is_public(): void
    {
        $this->getJson('/api/v1/service-areas/zones')
            ->assertOk()
            ->assertJsonCount(1, 'data.zones')
            ->assertJsonPath('data.zones.0.services.food', true)
            ->assertJsonCount(4, 'data.zones.0.polygon')
            ->assertJsonPath('data.zones.0.polygon.0.latitude', 21.02);
    }

    public function test_admin_area_requests_rank_areas_and_export_csv(): void
    {
        $this->seedVotes();

        Sanctum::actingAs($this->limitedAdmin(['area_requests.view', 'area_requests.export']), ['*']);

        $this->getJson('/api/v1/admin/area-requests')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.area_key', 'pin:751001')
            ->assertJsonPath('data.0.votes', 3)
            ->assertJsonPath('data.0.signed_in_voters', 1)
            ->assertJsonPath('data.0.services.food', 2)
            ->assertJsonPath('data.1.votes', 1)
            ->assertJsonPath('meta.summary.total_votes', 4)
            ->assertJsonPath('meta.summary.areas', 2);

        $this->getJson('/api/v1/admin/area-requests?district=Cuttack')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.area_key', 'pin:753001');

        $this->getJson('/api/v1/admin/area-requests?from='.now()->addDay()->toDateString())
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->getJson('/api/v1/admin/area-requests/filters')
            ->assertOk()
            ->assertJsonPath('data.states', ['Odisha'])
            ->assertJsonPath('data.districts', ['Cuttack', 'Khordha']);

        $csv = $this->get('/api/v1/admin/area-requests/export')->assertOk()->streamedContent();
        $this->assertStringContainsString('"Saheed Nagar (751001)","Saheed Nagar",Khordha,Odisha,751001,3,3,1,2,0,0,1', $csv);
    }

    public function test_area_requests_need_their_own_permission(): void
    {
        Sanctum::actingAs($this->limitedAdmin(['zones.view']), ['*']);
        $this->getJson('/api/v1/admin/area-requests')->assertForbidden();

        Sanctum::actingAs($this->limitedAdmin(['area_requests.view']), ['*']);
        $this->getJson('/api/v1/admin/area-requests')->assertOk();
        $this->get('/api/v1/admin/area-requests/export')->assertForbidden();

        Sanctum::actingAs(User::factory()->create(['user_type' => 'customer']), ['*']);
        $this->getJson('/api/v1/admin/area-requests')->assertForbidden();
    }

    private function seedVotes(): void
    {
        $user = User::factory()->create(['user_type' => 'customer']);
        $rows = [
            ['voter_key' => 'u:'.$user->id, 'user_id' => $user->id, 'service' => 'food'],
            ['voter_key' => 'd:aaa', 'device_hash' => 'aaa', 'service' => 'food'],
            ['voter_key' => 'd:bbb', 'device_hash' => 'bbb', 'service' => 'all'],
        ];

        foreach ($rows as $row) {
            ServiceAreaVote::create($row + [
                'area_key' => 'pin:751001', 'area_label' => 'Saheed Nagar (751001)', 'latitude' => 20.29, 'longitude' => 85.84,
                'pincode' => '751001', 'locality' => 'Saheed Nagar', 'district' => 'Khordha', 'state' => 'Odisha',
            ]);
        }

        ServiceAreaVote::create([
            'voter_key' => 'd:ccc', 'device_hash' => 'ccc', 'service' => 'ride',
            'area_key' => 'pin:753001', 'area_label' => 'Cuttack (753001)', 'latitude' => 20.46, 'longitude' => 85.88,
            'pincode' => '753001', 'locality' => 'Cuttack', 'district' => 'Cuttack', 'state' => 'Odisha',
        ]);
    }

    /**
     * @param  array{latitude: float, longitude: float}  $point
     */
    private function countUrl(array $point): string
    {
        return '/api/v1/service-area-votes?'.http_build_query($point);
    }

    private function makeZone(): Zone
    {
        return Zone::create([
            'name' => 'Balasore Central',
            'code' => 'ZONE-'.Str::upper(Str::random(6)),
            'type' => 'multi',
            'country' => 'IN',
            'food_enabled' => true,
            'grocery_enabled' => true,
            'ride_enabled' => false,
            'priority' => 1,
            'center_latitude' => 21.05,
            'center_longitude' => 86.5,
            'radius_km' => 3,
            'polygon' => [
                ['lat' => 21.02, 'lng' => 86.47],
                ['lat' => 21.02, 'lng' => 86.53],
                ['lat' => 21.08, 'lng' => 86.53],
                ['lat' => 21.08, 'lng' => 86.47],
            ],
            'is_active' => true,
        ]);
    }

    /**
     * @param  list<string>  $slugs
     */
    private function limitedAdmin(array $slugs): User
    {
        $role = Role::create(['slug' => 'ops_'.Str::lower(Str::random(6)), 'name' => 'Ops '.Str::random(6), 'is_system' => false]);
        $role->permissions()->sync(collect($slugs)->map(
            fn (string $slug) => Permission::firstOrCreate(['slug' => $slug], ['name' => $slug, 'module' => explode('.', $slug)[0]])->id
        ));

        $admin = User::factory()->create(['user_type' => 'admin', 'is_active' => true]);
        $admin->roles()->sync([$role->id]);

        return $admin;
    }
}
