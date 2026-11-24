<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\Role;
use App\Models\User;
use App\Models\Vendor;
use App\Models\Zone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DarkStoreTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $role = Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin']);
        $admin = User::factory()->create(['user_type' => 'admin', 'is_active' => true]);
        $admin->roles()->attach($role->id);

        return $admin;
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Koramangala Hub',
            'phone' => '9811111111',
            'address' => '80 Feet Road, Koramangala',
            'latitude' => 12.9352,
            'longitude' => 77.6245,
            'is_open' => true,
            'hours' => [['day' => 1, 'open' => '07:00', 'close' => '23:00', 'closed' => false]],
        ], $overrides);
    }

    private function createDarkStore(User $admin): Vendor
    {
        Role::firstOrCreate(['slug' => 'vendor'], ['name' => 'Vendor']);
        Sanctum::actingAs($admin, ['*']);

        $id = $this->postJson('/api/v1/admin/dark-stores', $this->payload())
            ->assertCreated()
            ->json('data.id');

        return Vendor::findOrFail($id);
    }

    private function addStaff(Vendor $vendor, string $phone = '9822222222'): User
    {
        $id = $this->postJson("/api/v1/admin/dark-stores/{$vendor->id}/staff", [
            'name' => 'Picker One',
            'phone' => $phone,
            'email' => "staff{$phone}@example.com",
            'password' => 'secret-pass-1',
        ])->assertCreated()->json('data.id');

        return User::findOrFail($id);
    }

    private function groceryOrder(Vendor $vendor, string $status = 'ACCEPTED'): Order
    {
        $customer = User::factory()->create(['user_type' => 'customer', 'is_active' => true]);

        return Order::create([
            'order_number' => 'ORD_'.Str::upper(Str::random(8)),
            'user_id' => $customer->id,
            'vendor_id' => $vendor->id,
            'order_type' => 'grocery',
            'status' => $status,
            'payment_status' => 'paid',
            'payment_method' => 'cash_on_delivery',
            'subtotal' => 200,
            'delivery_fee' => 30,
            'total_amount' => 230,
            'delivery_slot_id' => null,
        ]);
    }

    public function test_admin_dark_store_edit_keeps_split_shift_hours(): void
    {
        $admin = $this->admin();
        $vendor = $this->createDarkStore($admin);

        $split = [
            ['day' => 1, 'closed' => false, 'slots' => [['open' => '07:00', 'close' => '12:00'], ['open' => '16:00', 'close' => '22:00']]],
            ['day' => 2, 'closed' => true],
        ];

        $this->putJson("/api/v1/admin/dark-stores/{$vendor->id}", ['hours' => $split, 'phone' => '9811111112'])->assertOk();

        $monday = $vendor->stores()->first()->opening_hours[1];
        $this->assertSame([['open' => '07:00', 'close' => '12:00'], ['open' => '16:00', 'close' => '22:00']], $monday['slots']);
        $this->assertSame('07:00', $monday['open']);

        // Overlapping slots and a fourth slot are refused.
        $this->putJson("/api/v1/admin/dark-stores/{$vendor->id}", ['hours' => [
            ['day' => 1, 'slots' => [['open' => '07:00', 'close' => '12:00'], ['open' => '11:00', 'close' => '14:00']]],
        ]])->assertStatus(422);
        $this->putJson("/api/v1/admin/dark-stores/{$vendor->id}", ['hours' => [
            ['day' => 1, 'slots' => [
                ['open' => '06:00', 'close' => '07:00'], ['open' => '08:00', 'close' => '09:00'],
                ['open' => '10:00', 'close' => '11:00'], ['open' => '12:00', 'close' => '13:00'],
            ]],
        ]])->assertStatus(422);

        $this->assertCount(2, $vendor->stores()->first()->opening_hours[1]['slots']);
    }

    public function test_admin_creates_an_approved_grocery_dark_store_with_admin_controlled_hours(): void
    {
        $admin = $this->admin();
        $vendor = $this->createDarkStore($admin);

        $this->assertTrue($vendor->is_dark_store);
        $this->assertSame('grocery', $vendor->vendor_type);
        $this->assertSame('approved', $vendor->status);

        $store = $vendor->stores()->first();
        $this->assertTrue($store->is_dark_store);
        $this->assertTrue($store->is_open);
        $this->assertSame('07:00', $store->opening_hours[1]['open']);
        $this->assertSame([['open' => '07:00', 'close' => '23:00']], $store->opening_hours[1]['slots']);

        $this->getJson('/api/v1/admin/dark-stores')
            ->assertOk()
            ->assertJsonPath('data.0.id', $vendor->id);

        $this->putJson("/api/v1/admin/dark-stores/{$vendor->id}", ['is_open' => false, 'name' => 'HSR Hub'])
            ->assertOk()
            ->assertJsonPath('data.name', 'HSR Hub')
            ->assertJsonPath('data.store.is_open', false);

        $this->getJson('/api/v1/admin/dashboard')
            ->assertOk()
            ->assertJsonPath('data.counts.total_dark_stores', 1);
    }

    public function test_dark_store_list_shows_and_filters_by_state_district_and_zone(): void
    {
        $baleswar = District::factory()->create(['name' => 'Baleswar']);
        $bhadrak = District::factory()->create(['name' => 'Bhadrak', 'state_id' => $baleswar->state_id]);
        $soro = Zone::create(['name' => 'Soro', 'code' => 'SORO', 'district_id' => $baleswar->id]);
        $bhadrakZone = Zone::create(['name' => 'Bhadrak Town', 'code' => 'BDK', 'district_id' => $bhadrak->id]);

        Role::firstOrCreate(['slug' => 'vendor'], ['name' => 'Vendor']);
        Sanctum::actingAs($this->admin(), ['*']);
        $soroHub = $this->postJson('/api/v1/admin/dark-stores', $this->payload(['name' => 'Soro Hub', 'zone_id' => $soro->id]))
            ->assertCreated()
            ->assertJsonPath('data.district.name', 'Baleswar')
            ->json('data.id');
        $this->postJson('/api/v1/admin/dark-stores', $this->payload(['name' => 'Bhadrak Hub', 'phone' => '9811111112', 'zone_id' => $bhadrakZone->id]))
            ->assertCreated();

        $this->getJson('/api/v1/admin/dark-stores')->assertOk()->assertJsonCount(2, 'data');

        $this->getJson('/api/v1/admin/dark-stores?district_id='.$baleswar->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $soroHub)
            ->assertJsonPath('data.0.zone.name', 'Soro')
            ->assertJsonPath('data.0.state_id', $baleswar->state_id);

        $this->getJson('/api/v1/admin/dark-stores?zone_id='.$bhadrakZone->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.district.name', 'Bhadrak');

        $this->getJson('/api/v1/admin/dark-stores?state_id='.$baleswar->state_id)
            ->assertOk()
            ->assertJsonCount(2, 'data');
    }

    public function test_non_admin_cannot_manage_dark_stores(): void
    {
        $user = User::factory()->create(['user_type' => 'customer', 'is_active' => true]);
        Sanctum::actingAs($user, ['*']);

        $this->postJson('/api/v1/admin/dark-stores', $this->payload())->assertForbidden();
        $this->assertSame(0, Vendor::where('is_dark_store', true)->count());
    }

    public function test_staff_sees_only_their_store_orders_and_runs_picking_and_packing(): void
    {
        $admin = $this->admin();
        $darkStore = $this->createDarkStore($admin);
        $staff = $this->addStaff($darkStore);
        $this->assertTrue($staff->hasRole('dark_store_staff'));

        $ownOrder = $this->groceryOrder($darkStore);

        $otherOwner = User::factory()->create(['user_type' => 'vendor']);
        $otherVendor = Vendor::create([
            'user_id' => $otherOwner->id, 'business_name' => 'Other Mart', 'owner_name' => 'X',
            'phone' => '9833333333', 'vendor_type' => 'grocery', 'status' => 'approved', 'is_active' => true,
        ]);
        $foreignOrder = $this->groceryOrder($otherVendor);

        Sanctum::actingAs($staff, ['*']);

        $this->getJson('/api/v1/vendor/me')
            ->assertOk()
            ->assertJsonPath('data.vendor.id', $darkStore->id)
            ->assertJsonPath('data.is_vendor_staff', true);

        $ids = collect($this->getJson('/api/v1/vendor/orders')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$ownOrder->id], $ids);

        $this->getJson("/api/v1/vendor/orders/{$foreignOrder->id}")->assertNotFound();
        $this->postJson("/api/v1/vendor/orders/{$foreignOrder->id}/picking")->assertNotFound();

        $this->postJson("/api/v1/vendor/orders/{$ownOrder->id}/picking")->assertOk();
        $this->postJson("/api/v1/vendor/orders/{$ownOrder->id}/packing")->assertOk();
        $this->postJson("/api/v1/vendor/orders/{$ownOrder->id}/packed")->assertOk();

        $ownOrder->refresh();
        $this->assertSame('PACKED', $ownOrder->status);
        $this->assertNotNull($ownOrder->picking_at);
        $this->assertNotNull($ownOrder->packing_at);
        $this->assertNotNull($ownOrder->packed_at);

        $history = OrderStatusHistory::where('order_id', $ownOrder->id)->orderBy('id')->pluck('new_status')->all();
        $this->assertSame(['PICKING', 'PACKING', 'PACKED'], $history);
    }

    public function test_packing_cannot_skip_picking_and_food_orders_reject_fulfilment_steps(): void
    {
        $admin = $this->admin();
        $darkStore = $this->createDarkStore($admin);
        $staff = $this->addStaff($darkStore);
        $order = $this->groceryOrder($darkStore);
        $food = $this->groceryOrder($darkStore);
        $food->update(['order_type' => 'food']);

        Sanctum::actingAs($staff, ['*']);

        $this->postJson("/api/v1/vendor/orders/{$order->id}/packing")->assertStatus(409);
        $this->assertSame('ACCEPTED', $order->fresh()->status);

        $this->postJson("/api/v1/vendor/orders/{$food->id}/picking")->assertStatus(422);
    }

    public function test_staff_are_blocked_from_owner_only_areas_and_lose_access_when_removed(): void
    {
        $admin = $this->admin();
        $darkStore = $this->createDarkStore($admin);
        $staff = $this->addStaff($darkStore);

        Sanctum::actingAs($staff, ['*']);
        $this->getJson('/api/v1/vendor/earnings')->assertForbidden();
        $this->getJson('/api/v1/vendor/payouts')->assertForbidden();
        $this->putJson('/api/v1/vendor/profile', ['business_name' => 'Hijack'])->assertForbidden();
        $this->assertSame('Koramangala Hub', $darkStore->fresh()->business_name);

        Sanctum::actingAs($admin, ['*']);
        $this->deleteJson("/api/v1/admin/dark-stores/{$darkStore->id}/staff/{$staff->id}")->assertOk();

        $staff->refresh();
        $this->assertFalse($staff->hasRole('dark_store_staff'));
        Sanctum::actingAs($staff, ['*']);
        $this->getJson('/api/v1/vendor/orders')->assertForbidden();
    }

    public function test_staff_cannot_be_created_over_an_existing_account(): void
    {
        $admin = $this->admin();
        $darkStore = $this->createDarkStore($admin);
        $existing = User::factory()->create(['phone' => '9844444444']);

        $this->postJson("/api/v1/admin/dark-stores/{$darkStore->id}/staff", [
            'name' => 'Takeover', 'phone' => '9844444444',
        ])->assertStatus(422);

        $this->assertFalse($existing->fresh()->hasRole('dark_store_staff'));
    }

    public function test_regular_vendor_owner_keeps_working(): void
    {
        $role = Role::firstOrCreate(['slug' => 'vendor'], ['name' => 'Vendor']);
        $owner = User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);
        $owner->roles()->attach($role->id);
        $vendor = Vendor::create([
            'user_id' => $owner->id, 'business_name' => 'Fresh Mart', 'owner_name' => 'Y',
            'phone' => '9855555555', 'vendor_type' => 'grocery', 'status' => 'approved', 'is_active' => true,
        ]);
        $order = $this->groceryOrder($vendor);

        Sanctum::actingAs($owner, ['*']);

        $this->getJson('/api/v1/vendor/me')->assertOk()->assertJsonPath('data.vendor.id', $vendor->id);
        $this->postJson("/api/v1/vendor/orders/{$order->id}/picking")->assertOk();
        $this->getJson('/api/v1/vendor/earnings')->assertOk();
    }
}
