<?php

namespace Tests\Feature;

use App\Jobs\NotifyZoneServicePauseChange;
use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Models\Notification;
use App\Models\Role;
use App\Models\User;
use App\Models\VehicleType;
use App\Models\Vendor;
use App\Models\Zone;
use App\Models\ZoneServiceClosure;
use App\Services\Maps\ZoneClosureService;
use App\Services\Notifications\NotificationDispatcher;
use Database\Seeders\ConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Pausing / reopening a service in a zone notifies (inbox + push, queued) the
 * vendors whose vertical is paused and the partners / drivers working in the
 * zone for that service.
 */
class ZoneServicePauseNotificationsTest extends TestCase
{
    use RefreshDatabase;

    private Zone $zone;

    private Zone $otherZone;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->seed(ConfigurationSeeder::class);

        $this->zone = $this->makeZone('Central');
        $this->otherZone = $this->makeZone('North');
    }

    public function test_pausing_queues_the_notification_instead_of_sending_it_in_the_request(): void
    {
        Queue::fake();
        $this->actingAsAdmin();

        $id = $this->postJson("/api/v1/admin/zones/{$this->zone->id}/closures", [
            'service' => 'food',
            'reason_code' => 'festival',
            'until_further_notice' => true,
        ])->assertCreated()->json('data.id');

        Queue::assertPushed(NotifyZoneServicePauseChange::class, fn (NotifyZoneServicePauseChange $job) => $job->closureId === $id && $job->change === 'paused');

        $this->postJson("/api/v1/admin/zones/{$this->zone->id}/closures/{$id}/reopen")->assertOk();

        Queue::assertPushed(NotifyZoneServicePauseChange::class, fn (NotifyZoneServicePauseChange $job) => $job->closureId === $id && $job->change === 'resumed');
        $this->assertSame(0, Notification::query()->count());
    }

    public function test_a_food_pause_notifies_food_vendors_and_food_partners_in_the_zone_only(): void
    {
        $foodVendor = $this->vendor('restaurant');
        $staff = User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);
        $foodVendor->staff()->attach($staff->id, ['role' => 'manager']);
        $groceryVendor = $this->vendor('grocery');
        $elsewhereVendor = $this->vendor('restaurant', $this->otherZone);
        $pendingVendor = $this->vendor('restaurant', status: 'pending');

        $foodPartner = $this->partner(['food']);
        $groceryPartner = $this->partner(['grocery']);
        $elsewherePartner = $this->partner(['food'], $this->otherZone);
        $driver = $this->driver();

        $this->actingAsAdmin();
        $this->postJson("/api/v1/admin/zones/{$this->zone->id}/closures", [
            'service' => 'food',
            'reason_code' => 'festival',
            'message' => 'Diwali night',
            'until_further_notice' => true,
        ])->assertCreated();

        $this->assertNotifiedOnce($foodVendor->user_id, 'vendor.zone_service_paused');
        $this->assertNotifiedOnce($staff->id, 'vendor.zone_service_paused');
        $this->assertNotifiedOnce($foodPartner->user_id, 'partner.zone_service_paused');

        foreach ([$groceryVendor->user_id, $elsewhereVendor->user_id, $pendingVendor->user_id, $groceryPartner->user_id, $elsewherePartner->user_id, $driver->user_id] as $userId) {
            $this->assertSame(0, Notification::query()->where('user_id', $userId)->count());
        }

        $vendorNote = Notification::query()->where('user_id', $foodVendor->user_id)->sole();
        $this->assertSame('Food deliveries paused in Central', $vendorNote->title);
        $this->assertSame('Vooket has paused food deliveries in your zone: Festival. Expected back: until further notice. You will not get new orders until then.', $vendorNote->body);
        $this->assertSame('zone_service_closure', $vendorNote->reference_type);
        $this->assertSame('food', $vendorNote->data['service']);

        $partnerNote = Notification::query()->where('user_id', $foodPartner->user_id)->sole();
        $this->assertStringContainsString('You will not get new jobs here until then.', $partnerNote->body);
        $this->assertSame('delivery_partner', $partnerNote->data['audience']);
    }

    public function test_a_ride_pause_reaches_drivers_with_the_reason_and_reopen_time(): void
    {
        $driver = $this->driver();
        $foodVendor = $this->vendor('restaurant');
        $partner = $this->partner(['food']);

        $this->actingAsAdmin();
        $this->travelTo(now()->setTimezone('Asia/Kolkata')->setTime(10, 0)->utc());
        $this->postJson("/api/v1/admin/zones/{$this->zone->id}/closures", [
            'service' => 'ride',
            'reason_code' => 'riot',
            'reopens_at' => now()->addHours(6)->toIso8601String(),
        ])->assertCreated();

        $note = Notification::query()->where('user_id', $driver->user_id)->sole();
        $this->assertSame('driver.zone_service_paused', $note->data['event']);
        $this->assertSame('Rides paused in Central', $note->title);
        $this->assertSame('Vooket has paused rides in your zone: Riot / law & order. Expected back today, 4:00 PM. You will not get new ride requests here until then.', $note->body);
        $this->assertNotNull($note->data['reopens_at']);

        $this->assertSame(0, Notification::query()->whereIn('user_id', [$foodVendor->user_id, $partner->user_id])->count());
    }

    public function test_pausing_all_services_notifies_every_vendor_partner_and_driver_in_the_zone(): void
    {
        $foodVendor = $this->vendor('restaurant');
        $groceryVendor = $this->vendor('grocery');
        $partner = $this->partner(['grocery']);
        $driver = $this->driver();

        $this->actingAsAdmin();
        $this->postJson("/api/v1/admin/zones/{$this->zone->id}/closures", [
            'service' => 'all',
            'reason_code' => 'riot',
            'until_further_notice' => true,
        ])->assertCreated();

        $this->assertNotifiedOnce($foodVendor->user_id, 'vendor.zone_service_paused');
        $this->assertNotifiedOnce($groceryVendor->user_id, 'vendor.zone_service_paused');
        $this->assertNotifiedOnce($partner->user_id, 'partner.zone_service_paused');
        $this->assertNotifiedOnce($driver->user_id, 'driver.zone_service_paused');
    }

    public function test_reopening_manually_or_on_schedule_sends_service_resumed(): void
    {
        $vendor = $this->vendor('grocery');
        $driver = $this->driver();
        $admin = $this->actingAsAdmin();

        $grocery = ZoneServiceClosure::factory()->for($this->zone)->service('grocery')->untilFurtherNotice()->create(['closed_by' => $admin->id]);
        $this->postJson("/api/v1/admin/zones/{$this->zone->id}/closures/{$grocery->id}/reopen")->assertOk();

        $note = Notification::query()->where('user_id', $vendor->user_id)->sole();
        $this->assertSame('vendor.zone_service_resumed', $note->data['event']);
        $this->assertSame('Grocery deliveries back on in Central', $note->title);
        $this->assertSame('Grocery deliveries in your zone have reopened. You can take new orders again.', $note->body);

        ZoneServiceClosure::factory()->for($this->zone)->service('ride')->create(['reopens_at' => now()->addHour()]);
        $this->travel(2)->hours();
        $this->artisan('zones:reopen-due-closures')->assertSuccessful();

        $this->assertNotifiedOnce($driver->user_id, 'driver.zone_service_resumed');
    }

    public function test_a_pause_reopened_before_the_job_runs_sends_no_paused_notification(): void
    {
        $vendor = $this->vendor('restaurant');
        $closure = ZoneServiceClosure::factory()->for($this->zone)->service('food')->reopened()->create();

        (new NotifyZoneServicePauseChange($closure->id, NotifyZoneServicePauseChange::PAUSED))->handle(
            app(ZoneClosureService::class),
            app(NotificationDispatcher::class),
        );

        $this->assertSame(0, Notification::query()->where('user_id', $vendor->user_id)->count());
    }

    public function test_each_app_inbox_lists_its_own_pause_notifications(): void
    {
        $user = User::factory()->create();
        foreach (['vendor', 'partner', 'driver'] as $prefix) {
            Notification::create([
                'user_id' => $user->id,
                'title' => 'Paused',
                'body' => 'Paused',
                'type' => 'system',
                'channel' => 'in_app',
                'data' => ['event' => "{$prefix}.zone_service_paused"],
                'is_read' => false,
            ]);
        }
        Sanctum::actingAs($user, ['*']);

        foreach (['vendor' => 'vendor', 'delivery_partner' => 'partner', 'driver' => 'driver'] as $audience => $prefix) {
            $this->getJson("/api/v1/notifications?audience={$audience}")
                ->assertOk()
                ->assertJsonCount(1, 'data.data')
                ->assertJsonPath('data.data.0.data.event', "{$prefix}.zone_service_paused");
        }
    }

    // ------------------------------------------------------------------
    // helpers
    // ------------------------------------------------------------------

    private function assertNotifiedOnce(int $userId, string $event): void
    {
        $this->assertSame(
            1,
            Notification::query()->where('user_id', $userId)->where('data->event', $event)->count(),
            "User {$userId} should get exactly one {$event} notification."
        );
    }

    private function makeZone(string $name): Zone
    {
        return Zone::create([
            'name' => $name,
            'code' => Str::upper(Str::random(3)).'-'.Str::upper(Str::random(5)),
            'type' => 'multi',
            'country' => 'IN',
            'food_enabled' => true,
            'grocery_enabled' => true,
            'ride_enabled' => true,
            'priority' => 10,
            'center_latitude' => 12.97,
            'center_longitude' => 77.59,
            'radius_km' => 3,
            'is_active' => true,
        ]);
    }

    private function actingAsAdmin(): User
    {
        $role = Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin']);
        $admin = User::factory()->create(['user_type' => 'super_admin', 'is_active' => true]);
        $admin->roles()->sync([$role->id]);
        Sanctum::actingAs($admin);

        return $admin;
    }

    private function vendor(string $type, ?Zone $zone = null, string $status = 'approved'): Vendor
    {
        $user = User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);

        return Vendor::create([
            'user_id' => $user->id,
            'business_name' => 'Store '.Str::random(5),
            'owner_name' => 'Owner',
            'phone' => '9'.random_int(100000000, 999999999),
            'vendor_type' => $type,
            'status' => $status,
            'is_active' => true,
            'zone_id' => ($zone ?? $this->zone)->id,
        ]);
    }

    /**
     * @param  list<string>  $services
     */
    private function partner(array $services, ?Zone $zone = null): DeliveryPartner
    {
        return DeliveryPartner::create([
            'user_id' => User::factory()->create(['user_type' => 'delivery_partner', 'is_active' => true])->id,
            'status' => 'approved',
            'service_type' => $services[0],
            'service_types' => $services,
            'current_zone_id' => ($zone ?? $this->zone)->id,
        ]);
    }

    private function driver(): Driver
    {
        return Driver::create([
            'user_id' => User::factory()->create(['user_type' => 'driver', 'is_active' => true])->id,
            'vehicle_type_id' => VehicleType::factory()->create(['is_active' => true])->id,
            'status' => 'approved',
            'vehicle_number' => 'KA01AB'.random_int(1000, 9999),
            'license_number' => 'KA01'.random_int(10000000, 99999999),
            'current_zone_id' => $this->zone->id,
        ]);
    }
}
