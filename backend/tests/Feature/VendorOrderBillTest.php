<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\Role;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class VendorOrderBillTest extends TestCase
{
    use RefreshDatabase;

    public function test_vendor_prints_an_a4_bill_with_outlet_items_charges_and_masked_customer_phone(): void
    {
        [$vendorUser, $vendor] = $this->makeVendor('Spice Villa');
        $order = $this->makeOrder($vendor);

        Sanctum::actingAs($vendorUser, ['*']);

        $response = $this->get("/api/v1/vendor/orders/{$order->id}/bill")->assertOk();

        $this->assertStringStartsWith('text/html', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        $response->assertSeeText('Vooket')
            ->assertSeeText('Spice Villa Koramangala')
            ->assertSeeText('12 MG Road, Bengaluru')
            ->assertSeeText('GSTIN: 29ABCDE1234F1Z5')
            ->assertSeeText($order->order_number)
            ->assertSeeText('Asha Rao')
            ->assertSeeText('98xxxxxx10')
            ->assertDontSeeText('9876543210')
            ->assertSeeText('Paneer Tikka (Large)')
            ->assertSeeText('Extras: Cheese')
            ->assertSeeText('Less spicy')
            ->assertSeeText('Item total')
            ->assertSeeText('Packaging charges')
            ->assertSeeText('Delivery fee')
            ->assertSeeText('Discount (SAVE20)')
            ->assertSeeText('-₹20.00')
            ->assertSeeText('₹270.00')
            ->assertSeeText('Taxes included in item prices: ₹11.90')
            ->assertSeeText('COD')
            ->assertSeeText('Cash to collect')
            ->assertDontSeeText('KITCHEN ORDER TICKET');
    }

    public function test_thermal_bill_uses_the_chosen_roll_width_and_starts_with_a_kitchen_ticket(): void
    {
        [$vendorUser, $vendor] = $this->makeVendor('Spice Villa');
        $order = $this->makeOrder($vendor);

        Sanctum::actingAs($vendorUser, ['*']);

        $this->get("/api/v1/vendor/orders/{$order->id}/bill?layout=thermal&paper=58")
            ->assertOk()
            ->assertSeeText('KITCHEN ORDER TICKET')
            ->assertSee('width: 48mm', false)
            ->assertSeeText('2 x')
            ->assertSeeText('GRAND TOTAL');

        $this->get("/api/v1/vendor/orders/{$order->id}/bill?layout=thermal&paper=80&kot=0")
            ->assertOk()
            ->assertSee('width: 72mm', false)
            ->assertDontSeeText('KITCHEN ORDER TICKET');
    }

    public function test_bill_is_available_as_a_pdf(): void
    {
        [$vendorUser, $vendor] = $this->makeVendor('Spice Villa');
        $order = $this->makeOrder($vendor);

        Sanctum::actingAs($vendorUser, ['*']);

        $response = $this->get("/api/v1/vendor/orders/{$order->id}/bill?format=pdf")->assertOk();

        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', (string) $response->getContent());
    }

    public function test_unknown_print_options_are_rejected(): void
    {
        [$vendorUser, $vendor] = $this->makeVendor('Spice Villa');
        $order = $this->makeOrder($vendor);

        Sanctum::actingAs($vendorUser, ['*']);

        $this->getJson("/api/v1/vendor/orders/{$order->id}/bill?layout=thermal&paper=72")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('paper');
    }

    public function test_vendor_cannot_print_another_vendors_order_or_an_unpaid_online_order(): void
    {
        [$vendorUser, $vendor] = $this->makeVendor('Spice Villa');
        [, $otherVendor] = $this->makeVendor('Other Kitchen');
        $foreign = $this->makeOrder($otherVendor);
        $unpaidOnline = $this->makeOrder($vendor, ['payment_method' => 'online', 'payment_status' => 'pending']);

        Sanctum::actingAs($vendorUser, ['*']);

        $this->getJson("/api/v1/vendor/orders/{$foreign->id}/bill")->assertNotFound();
        $this->postJson("/api/v1/vendor/orders/{$foreign->id}/bill/link")->assertNotFound();
        $this->getJson("/api/v1/vendor/orders/{$unpaidOnline->id}/bill")->assertNotFound();
    }

    public function test_customers_and_guests_cannot_print_vendor_bills(): void
    {
        [, $vendor] = $this->makeVendor('Spice Villa');
        $order = $this->makeOrder($vendor);

        $this->getJson("/api/v1/vendor/orders/{$order->id}/bill")->assertUnauthorized();

        Sanctum::actingAs($order->user, ['*']);
        $this->getJson("/api/v1/vendor/orders/{$order->id}/bill")->assertForbidden();
    }

    public function test_signed_link_opens_the_bill_without_a_token_and_rejects_tampering(): void
    {
        [$vendorUser, $vendor] = $this->makeVendor('Spice Villa');
        $order = $this->makeOrder($vendor);
        $paidOnline = $this->makeOrder($vendor, ['payment_method' => 'online', 'payment_status' => 'paid']);

        Sanctum::actingAs($vendorUser, ['*']);

        $url = $this->postJson("/api/v1/vendor/orders/{$order->id}/bill/link", [
            'layout' => 'thermal',
            'paper' => 58,
            'autoprint' => true,
        ])->assertOk()->json('data.url');

        $this->app['auth']->forgetGuards();

        $this->get($url)
            ->assertOk()
            ->assertSeeText('KITCHEN ORDER TICKET')
            ->assertSee('window.print()', false);

        $this->getJson(str_replace("/vendor-bills/{$order->id}?", "/vendor-bills/{$paidOnline->id}?", $url))->assertForbidden();
        $this->getJson(str_replace('paper=58', 'paper=80', $url))->assertForbidden();
        $this->getJson("/api/v1/vendor-bills/{$order->id}?vendor={$vendor->id}")->assertForbidden();
    }

    public function test_signed_link_expires(): void
    {
        [$vendorUser, $vendor] = $this->makeVendor('Spice Villa');
        $order = $this->makeOrder($vendor);

        Sanctum::actingAs($vendorUser, ['*']);
        $url = $this->postJson("/api/v1/vendor/orders/{$order->id}/bill/link")->assertOk()->json('data.url');

        $this->travel((int) config('orders.bills.signed_link_minutes') + 1)->minutes();

        $this->getJson($url)->assertForbidden();
    }

    public function test_ring_duration_defaults_to_five_minutes_and_follows_the_admin_setting(): void
    {
        [$vendorUser] = $this->makeVendor('Spice Villa');

        Sanctum::actingAs($vendorUser, ['*']);

        AppSetting::where('key', 'vendor_new_order_ring_minutes')->delete();

        $this->getJson('/api/v1/vendor/order-alerts/settings')
            ->assertOk()
            ->assertJsonPath('data.ring_minutes', 5)
            ->assertJsonPath('data.thermal_widths', [58, 80]);

        AppSetting::updateOrCreate(['key' => 'vendor_new_order_ring_minutes'], ['group' => 'vendor', 'label' => 'New Order Ring (minutes)', 'value' => '8', 'type' => 'number']);
        $this->getJson('/api/v1/vendor/order-alerts/settings')->assertJsonPath('data.ring_minutes', 8);

        AppSetting::where('key', 'vendor_new_order_ring_minutes')->update(['value' => '500']);
        $this->getJson('/api/v1/vendor/order-alerts/settings')->assertJsonPath('data.ring_minutes', 30);
    }

    public function test_admin_sets_the_ring_duration_from_the_seeded_setting_within_limits(): void
    {
        $role = Role::updateOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin', 'is_system' => true]);
        $admin = User::factory()->create(['user_type' => 'super_admin', 'is_active' => true]);
        $admin->roles()->sync([$role->id]);
        $headers = ['Authorization' => 'Bearer '.$admin->createToken('test')->plainTextToken];

        $setting = AppSetting::where('key', 'vendor_new_order_ring_minutes')->firstOrFail();
        $this->assertSame('5', $setting->value);

        $this->putJson("/api/v1/admin/app-settings/{$setting->id}", ['value' => 0], $headers)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('value');
        $this->putJson("/api/v1/admin/app-settings/{$setting->id}", ['value' => 31], $headers)
            ->assertUnprocessable();
        $this->putJson("/api/v1/admin/app-settings/{$setting->id}", ['value' => 3], $headers)
            ->assertOk();

        [$vendorUser] = $this->makeVendor('Spice Villa');
        $this->app['auth']->forgetGuards();

        $this->withToken($vendorUser->createToken('vendor')->plainTextToken)
            ->getJson('/api/v1/vendor/order-alerts/settings')
            ->assertJsonPath('data.ring_minutes', 3);
    }

    /**
     * @return array{0: User, 1: Vendor}
     */
    private function makeVendor(string $name): array
    {
        $role = Role::firstOrCreate(['slug' => 'vendor'], ['name' => 'Vendor']);
        $vendorUser = User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);
        $vendorUser->roles()->attach($role->id);

        $vendor = Vendor::create([
            'user_id' => $vendorUser->id,
            'business_name' => $name,
            'owner_name' => 'Rahul Sharma',
            'phone' => '9898989898',
            'vendor_type' => 'restaurant',
            'gst_number' => '29abcde1234f1z5',
            'status' => 'approved',
            'is_active' => true,
        ]);

        return [$vendorUser, $vendor];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeOrder(Vendor $vendor, array $overrides = []): Order
    {
        $customer = User::where('phone', '9876543210')->first() ?? User::factory()->create([
            'name' => 'Asha Rao',
            'phone' => '9876543210',
            'country_code' => '+91',
            'user_type' => 'customer',
            'is_active' => true,
        ]);

        $restaurant = Restaurant::create([
            'vendor_id' => $vendor->id,
            'name' => $vendor->business_name.' Koramangala',
            'slug' => Str::slug($vendor->business_name).'-'.Str::lower(Str::random(6)),
            'address' => '12 MG Road, Bengaluru',
            'latitude' => 12.97,
            'longitude' => 77.59,
        ]);

        $order = Order::create(array_merge([
            'order_number' => 'ORD_'.Str::upper(Str::random(8)),
            'user_id' => $customer->id,
            'vendor_id' => $vendor->id,
            'restaurant_id' => $restaurant->id,
            'order_type' => 'food',
            'status' => 'PENDING',
            'payment_status' => 'pending',
            'payment_method' => 'cash_on_delivery',
            'subtotal' => 250,
            'tax_amount' => 11.90,
            'packaging_fee' => 10,
            'delivery_fee' => 30,
            'discount_amount' => 20,
            'coupon_discount' => 20,
            'coupon_code' => 'SAVE20',
            'total_amount' => 270,
        ], $overrides));

        $product = Product::create([
            'vendor_id' => $vendor->id,
            'restaurant_id' => $restaurant->id,
            'category_id' => Category::factory()->create(['type' => 'food'])->id,
            'name' => 'Paneer Tikka',
            'slug' => 'paneer-tikka-'.Str::lower(Str::random(6)),
            'price' => 125,
            'type' => 'food',
        ]);

        OrderItem::create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'product_name' => 'Paneer Tikka',
            'quantity' => 2,
            'unit_price' => 125,
            'price_snapshot' => 125,
            'line_total' => 250,
            'selected_options' => [['group_name' => 'Extras', 'option_name' => 'Cheese', 'price' => 20]],
            'special_instructions' => 'Less spicy',
            'meta' => ['variant_name' => 'Large'],
        ]);

        return $order;
    }
}
