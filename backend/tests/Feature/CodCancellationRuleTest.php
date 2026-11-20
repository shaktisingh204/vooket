<?php

namespace Tests\Feature;

use App\Jobs\SendUserNotification;
use App\Models\AppSetting;
use App\Models\AuditLog;
use App\Models\CustomerAccountEvent;
use App\Models\Order;
use App\Models\Ride;
use App\Models\Role;
use App\Models\User;
use App\Models\VehicleType;
use App\Models\Vendor;
use App\Services\CodCancellationRuleService;
use App\Services\CustomerPaymentPermissionService;
use App\Services\DeliveryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Doc 2, requirement 2: two cancellations by the customer (orders and rides,
 * any reason) switch cash on delivery off, recorded as a System change.
 */
class CodCancellationRuleTest extends TestCase
{
    use RefreshDatabase;

    private const RULE_MESSAGE = 'Cash on delivery is disabled after 2 cancellations — pay online';

    private Vendor $vendor;

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake([SendUserNotification::class]);

        $vendorUser = User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);
        $this->vendor = Vendor::create([
            'user_id' => $vendorUser->id,
            'business_name' => 'Rule Kitchen',
            'owner_name' => 'Rule Owner',
            'phone' => '9898989111',
            'vendor_type' => 'restaurant',
            'status' => 'approved',
            'is_active' => true,
        ]);
    }

    public function test_second_customer_cancellation_disables_cod_and_records_system_history(): void
    {
        $customer = $this->customer();
        $order = $this->order($customer);
        $ride = $this->ride($customer);

        Sanctum::actingAs($customer);

        $this->postJson("/api/v1/orders/{$order->id}/cancel", ['reason' => 'Changed my mind'])->assertOk();
        $this->assertTrue($customer->fresh()->codEnabled(), 'One cancellation must not disable COD');

        $this->postJson("/api/v1/rides/{$ride->id}/cancel", ['reason' => 'Plans changed'])->assertOk();

        $this->assertFalse($customer->fresh()->codEnabled());

        $event = CustomerAccountEvent::where('user_id', $customer->id)->sole();
        $this->assertSame(CustomerAccountEvent::EVENT_PAYMENT_PERMISSION_CHANGED, $event->event);
        $this->assertSame(CustomerAccountEvent::ACTOR_SYSTEM, $event->actor_type);
        $this->assertSame('System', $event->actor_name);
        $this->assertNull($event->actor_id);
        $this->assertSame(['cod_enabled' => true], $event->old_values);
        $this->assertSame(['cod_enabled' => false], $event->new_values);
        $this->assertSame(CodCancellationRuleService::RULE, $event->meta['rule']);
        $this->assertSame([$order->id], $event->meta['order_ids']);
        $this->assertSame([$ride->id], $event->meta['ride_ids']);
        $this->assertSame(2, $event->meta['threshold']);

        Bus::assertDispatched(SendUserNotification::class);
    }

    public function test_cancellations_by_vendor_system_or_another_customer_do_not_count(): void
    {
        $customer = $this->customer();
        $other = $this->customer();

        // Vendor rejection and system expiry of this customer's orders.
        app(DeliveryService::class)->cancelOrder($this->order($customer), $this->vendor->user, 'Out of stock');
        app(DeliveryService::class)->cancelOrder($this->order($customer), null, 'Expired');

        // Another customer's own cancellations.
        Sanctum::actingAs($other);
        $this->postJson('/api/v1/orders/'.$this->order($other)->id.'/cancel')->assertOk();

        // This customer's single own cancellation.
        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/orders/'.$this->order($customer)->id.'/cancel')->assertOk();

        $this->assertTrue($customer->fresh()->codEnabled());
        $this->assertSame(0, CustomerAccountEvent::where('user_id', $customer->id)->count());
    }

    public function test_an_account_of_another_type_ordering_as_a_customer_is_counted_too(): void
    {
        $partnerCustomer = User::factory()->create(['user_type' => 'delivery_partner', 'is_active' => true]);
        Sanctum::actingAs($partnerCustomer);

        $this->postJson('/api/v1/orders/'.$this->order($partnerCustomer)->id.'/cancel')->assertOk();
        $this->postJson('/api/v1/orders/'.$this->order($partnerCustomer)->id.'/cancel')->assertOk();

        $this->assertFalse($partnerCustomer->fresh()->codEnabled());
    }

    public function test_threshold_is_admin_configurable_and_zero_switches_the_rule_off(): void
    {
        AppSetting::where('key', CodCancellationRuleService::SETTING_KEY)->update(['value' => '3']);

        $customer = $this->customer();
        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/orders/'.$this->order($customer)->id.'/cancel')->assertOk();
        $this->postJson('/api/v1/orders/'.$this->order($customer)->id.'/cancel')->assertOk();
        $this->assertTrue($customer->fresh()->codEnabled(), 'Two of three must not disable COD');

        AppSetting::where('key', CodCancellationRuleService::SETTING_KEY)->update(['value' => '0']);
        $this->postJson('/api/v1/orders/'.$this->order($customer)->id.'/cancel')->assertOk();
        $this->assertTrue($customer->fresh()->codEnabled(), 'A threshold of 0 switches the rule off');

        AppSetting::where('key', CodCancellationRuleService::SETTING_KEY)->update(['value' => '3']);
        $this->postJson('/api/v1/orders/'.$this->order($customer)->id.'/cancel')->assertOk();
        $this->assertFalse($customer->fresh()->codEnabled());
    }

    public function test_admin_reenable_gives_a_fresh_allowance(): void
    {
        $customer = $this->customer();
        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/orders/'.$this->order($customer)->id.'/cancel')->assertOk();
        $this->postJson('/api/v1/orders/'.$this->order($customer)->id.'/cancel')->assertOk();
        $this->assertFalse($customer->fresh()->codEnabled());

        $this->travel(1)->minutes();
        app(CustomerPaymentPermissionService::class)
            ->changeByAdmin($customer->fresh(), ['cod_enabled' => true], $this->admin(), 'Customer called support');
        $this->travel(1)->minutes();

        $this->postJson('/api/v1/orders/'.$this->order($customer)->id.'/cancel')->assertOk();
        $this->assertTrue($customer->fresh()->codEnabled(), 'Cancellations before the re-enable no longer count');

        $this->postJson('/api/v1/orders/'.$this->order($customer)->id.'/cancel')->assertOk();
        $this->assertFalse($customer->fresh()->codEnabled());
    }

    public function test_checkout_and_ride_booking_refuse_cash_with_the_rule_message(): void
    {
        $customer = $this->disabledByRule();
        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/orders', ['order_type' => 'food', 'payment_method' => 'cash_on_delivery'])
            ->assertStatus(422)
            ->assertJsonPath('message', self::RULE_MESSAGE)
            ->assertJsonPath('errors.reason.0', 'cod_disabled');

        // No method means cash on delivery.
        $this->postJson('/api/v1/orders', ['order_type' => 'grocery'])
            ->assertStatus(422)
            ->assertJsonPath('errors.reason.0', 'cod_disabled');

        $vehicleType = VehicleType::factory()->create();
        $this->postJson('/api/v1/rides', [
            'pickup_latitude' => 28.55,
            'pickup_longitude' => 77.10,
            'destination_latitude' => 28.63,
            'destination_longitude' => 77.21,
            'vehicle_type_id' => $vehicleType->id,
            'payment_method' => 'cash',
        ])
            ->assertStatus(422)
            ->assertJsonPath('message', self::RULE_MESSAGE)
            ->assertJsonPath('errors.reason.0', 'cod_disabled');

        // Wallet is still accepted past the permission check.
        $response = $this->postJson('/api/v1/orders', ['order_type' => 'food', 'payment_method' => 'wallet']);
        $this->assertNotSame(['cod_disabled'], $response->json('errors.reason'));
    }

    public function test_customer_can_read_their_payment_permissions(): void
    {
        Sanctum::actingAs($this->customer());
        $this->getJson('/api/v1/profile/payment-permissions')
            ->assertOk()
            ->assertJsonPath('data.cod_enabled', true)
            ->assertJsonPath('data.cod_disabled_reason', null)
            ->assertJsonPath('data.cancellation_threshold', 2);

        Sanctum::actingAs($this->disabledByRule());
        $this->getJson('/api/v1/profile/payment-permissions')
            ->assertOk()
            ->assertJsonPath('data.cod_enabled', false)
            ->assertJsonPath('data.cod_disabled_reason', 'cancellation_limit')
            ->assertJsonPath('data.cod_message', self::RULE_MESSAGE);

        $byAdmin = $this->customer();
        app(CustomerPaymentPermissionService::class)
            ->changeByAdmin($byAdmin, ['cod_enabled' => false], $this->admin(), 'Fake orders');
        Sanctum::actingAs($byAdmin->fresh());
        $this->getJson('/api/v1/profile/payment-permissions')
            ->assertOk()
            ->assertJsonPath('data.cod_disabled_reason', 'admin');
    }

    public function test_payment_permissions_require_authentication(): void
    {
        $this->getJson('/api/v1/profile/payment-permissions')->assertUnauthorized();
    }

    public function test_admin_threshold_setting_rejects_invalid_values(): void
    {
        $setting = AppSetting::where('key', CodCancellationRuleService::SETTING_KEY)->firstOrFail();
        $this->assertSame('2', $setting->value);

        Sanctum::actingAs($this->admin());

        foreach (['-1', 'abc', '2.5', '51', null] as $invalid) {
            $this->putJson("/api/v1/admin/app-settings/{$setting->id}", ['value' => $invalid])->assertStatus(422);
        }

        $this->assertSame(0, AuditLog::where('action', 'cod_cancellation_threshold_changed')->count(), 'Rejected values are not audited');

        $this->putJson("/api/v1/admin/app-settings/{$setting->id}", ['value' => '4'])->assertOk();
        $this->assertSame(4, app(CodCancellationRuleService::class)->threshold());

        $audit = AuditLog::where('action', 'cod_cancellation_threshold_changed')->sole();
        $this->assertSame(['value' => '2'], $audit->old_values);
        $this->assertSame(['value' => '4'], $audit->new_values);
    }

    public function test_customer_cannot_change_the_threshold(): void
    {
        $setting = AppSetting::where('key', CodCancellationRuleService::SETTING_KEY)->firstOrFail();

        Sanctum::actingAs($this->customer());
        $this->putJson("/api/v1/admin/app-settings/{$setting->id}", ['value' => '50'])->assertForbidden();

        $this->assertSame('2', $setting->fresh()->value);
    }

    private function disabledByRule(): User
    {
        $customer = $this->customer();
        $this->order($customer)->forceFill(['status' => 'CANCELLED', 'cancelled_at' => now(), 'cancelled_by_type' => 'customer', 'cancelled_by' => $customer->id])->save();
        $this->order($customer)->forceFill(['status' => 'CANCELLED', 'cancelled_at' => now(), 'cancelled_by_type' => 'customer', 'cancelled_by' => $customer->id])->save();

        $this->assertTrue(app(CodCancellationRuleService::class)->evaluate($customer->id));

        return $customer->fresh();
    }

    private function customer(): User
    {
        return User::factory()->create(['user_type' => 'customer', 'is_active' => true]);
    }

    private function admin(): User
    {
        $role = Role::updateOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin', 'is_system' => true]);
        $admin = User::create([
            'name' => 'Rule Admin',
            'email' => Str::random(8).'@example.com',
            'password' => Hash::make('secret'),
            'user_type' => 'super_admin',
            'is_active' => true,
        ]);
        $admin->roles()->sync([$role->id]);

        return $admin;
    }

    private function order(User $customer): Order
    {
        return Order::create([
            'order_number' => 'ORD_'.Str::upper(Str::random(8)),
            'user_id' => $customer->id,
            'vendor_id' => $this->vendor->id,
            'order_type' => 'food',
            'status' => 'PLACED',
            'payment_status' => 'pending',
            'payment_method' => 'cash_on_delivery',
            'subtotal' => 200,
            'delivery_fee' => 30,
            'total_amount' => 230,
        ]);
    }

    private function ride(User $customer): Ride
    {
        return Ride::create([
            'ride_number' => 'RIDE_'.Str::upper(Str::random(8)),
            'user_id' => $customer->id,
            'vehicle_type_id' => VehicleType::factory()->create()->id,
            'status' => Ride::STATUS_REQUESTING,
            'pickup_address' => 'Airport Road',
            'pickup_latitude' => 28.5562,
            'pickup_longitude' => 77.1000,
            'destination_address' => 'Connaught Place',
            'destination_latitude' => 28.6315,
            'destination_longitude' => 77.2167,
            'estimated_fare' => 200,
            'payment_method' => 'cash',
            'payment_status' => Ride::PAYMENT_STATUS_PENDING,
            'otp' => '1234',
        ]);
    }
}
