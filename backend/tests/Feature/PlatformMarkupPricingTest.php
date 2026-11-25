<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\AuditLog;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Category;
use App\Models\CommissionRule;
use App\Models\DeliveryPartner;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Restaurant;
use App\Models\Role;
use App\Models\User;
use App\Models\Vendor;
use App\Services\CommissionService;
use App\Services\DeliveryService;
use App\Services\OrderService;
use App\Services\Pricing\PlatformMarkupService;
use App\Support\Money;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PlatformMarkupPricingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    /**
     * @return array<string, array{int, int}>
     */
    public static function clientRoundingExamples(): array
    {
        return [
            '100.30 -> 100' => [10030, 10000],
            '100.50 -> 100' => [10050, 10000],
            '100.51 -> 101' => [10051, 10100],
            '100.75 -> 101' => [10075, 10100],
            '101.20 -> 101' => [10120, 10100],
            'whole rupee stays' => [10000, 10000],
            '0.51 -> 1' => [51, 100],
            '0.50 -> 0' => [50, 0],
        ];
    }

    #[DataProvider('clientRoundingExamples')]
    public function test_rounding_follows_the_client_rule(int $calculatedPaise, int $expectedPaise): void
    {
        $this->assertSame($expectedPaise, PlatformMarkupService::roundToRupeePaise($calculatedPaise));
    }

    public function test_markup_rounding_is_decided_on_the_exact_value_not_a_float(): void
    {
        // 120.00 + 3.75% = 124.50 exactly; as a float it is 124.50000000000001
        // and naive float rounding would charge 125.
        $this->assertSame(12400, PlatformMarkupService::customerPaise(12000, '3.75'));
        // 9.75 + 18% = 11.505 exactly (float 11.504999...): above .50, up.
        $this->assertSame(1200, PlatformMarkupService::customerPaise(975, '18'));
        // 10.45 + 10% = 11.495 exactly: at or below .50, down.
        $this->assertSame(1100, PlatformMarkupService::customerPaise(1045, '10'));
        // 83.75 + 20% = 100.50 exactly: down.
        $this->assertSame(10000, PlatformMarkupService::customerPaise(8375, '20'));
        // 83.76 + 20% = 100.512: up.
        $this->assertSame(10100, PlatformMarkupService::customerPaise(8376, '20'));
        $this->assertSame(12000, PlatformMarkupService::customerPaise(10000, '20'));
        $this->assertSame(0, PlatformMarkupService::customerPaise(0, '20'));
    }

    public function test_invalid_rates_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        PlatformMarkupService::customerPaise(10000, '100.01');
    }

    public function test_negative_rate_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        PlatformMarkupService::normaliseRate('-5');
    }

    public function test_mrp_caps_the_customer_price_and_records_the_reduced_markup(): void
    {
        $service = app(PlatformMarkupService::class);

        $capped = $service->quote('95', '20', '110');
        $this->assertSame('110.00', $capped['customer_price']);
        $this->assertSame('15.00', $capped['markup_amount']);
        $this->assertTrue($capped['capped_at_mrp']);
        $this->assertSame('15.79', $capped['effective_rate']);

        // An MRP with paise caps at the whole rupee below it (never above MRP).
        $this->assertSame('105.00', $service->quote('99', '20', '105.50')['customer_price']);

        // Never paise, never above MRP: when the vendor price and the MRP sit
        // inside the same rupee, the whole rupee below the MRP is charged and
        // the line carries a small negative markup (the vendor is paid the
        // customer price, see OrderService::markupLineSnapshot).
        $exact = $service->quote('99.50', '20', '99.50');
        $this->assertSame('99.00', $exact['customer_price']);
        $this->assertSame('-0.50', $exact['markup_amount']);
        $this->assertTrue($exact['capped_at_mrp']);

        // Below the MRP nothing is capped.
        $free = $service->quote('50', '20', '100');
        $this->assertSame('60.00', $free['customer_price']);
        $this->assertFalse($free['capped_at_mrp']);
    }

    public function test_rate_resolution_prefers_vendor_then_service_then_platform_then_default(): void
    {
        $service = app(PlatformMarkupService::class);
        $vendor = $this->restaurantVendor()[1];

        $this->assertSame(['rate' => '20.00', 'source' => 'platform'], $service->resolveRate($vendor, 'food'));

        $this->setting('markup_percent', null);
        $this->assertSame(['rate' => '20.00', 'source' => 'default'], app(PlatformMarkupService::class)->resolveRate($vendor, 'food'));

        $this->setting('markup_percent', '18');
        $this->setting('food_markup_percent', '15');
        $this->assertSame(['rate' => '15.00', 'source' => 'food'], app(PlatformMarkupService::class)->resolveRate($vendor, 'food'));
        $this->assertSame(['rate' => '18.00', 'source' => 'platform'], app(PlatformMarkupService::class)->resolveRate($vendor, 'grocery'));

        $vendor->forceFill(['price_markup_rate' => 12.5])->save();
        $this->assertSame(['rate' => '12.50', 'source' => 'vendor'], app(PlatformMarkupService::class)->resolveRate($vendor->fresh(), 'food'));
    }

    public function test_vendor_enters_their_price_and_customers_only_see_the_marked_up_price(): void
    {
        [$owner, $vendor, $category] = $this->restaurantVendor();
        Sanctum::actingAs($owner);

        $created = $this->postJson('/api/v1/vendor/products', [
            'name' => 'Paneer Tikka',
            'category_id' => $category->id,
            'vendor_price' => 100.43,
        ])->assertCreated()
            ->assertJsonPath('data.vendor_price', '100.43')
            ->assertJsonPath('data.price', '121.00')
            ->assertJsonPath('data.markup_rate', '20.00');

        $product = Product::findOrFail($created->json('data.id'));
        // 100.43 x 1.2 = 120.516 -> 121 (fraction above .50).
        $this->assertSame('100.43', $product->vendor_price);
        $this->assertSame('121.00', $product->price);

        $this->getJson('/api/v1/vendor/products')->assertOk()->assertJsonPath('data.0.vendor_price', '100.43');

        $customerView = $this->getJson("/api/v1/food/products/{$product->id}")->assertOk()->json('data');
        $this->assertStringNotContainsString('vendor_price', json_encode($customerView));
        $this->assertStringNotContainsString('markup_rate', json_encode($customerView));
    }

    public function test_older_clients_sending_price_are_read_as_the_vendor_price(): void
    {
        [$owner, , $category] = $this->restaurantVendor();
        Sanctum::actingAs($owner);

        $id = $this->postJson('/api/v1/vendor/products', [
            'name' => 'Dal Makhani',
            'category_id' => $category->id,
            'price' => 200,
        ])->assertCreated()->json('data.id');

        $this->assertSame('200.00', Product::find($id)->vendor_price);
        $this->assertSame('240.00', Product::find($id)->price);

        // An older client re-saving the form echoes the customer price back:
        // it must not be marked up a second time.
        $this->putJson("/api/v1/vendor/products/{$id}", ['price' => 240, 'name' => 'Dal Makhani Special'])->assertOk();
        $this->assertSame('200.00', Product::find($id)->vendor_price);
        $this->assertSame('240.00', Product::find($id)->price);

        // A real change through the old field is still a vendor price.
        $this->putJson("/api/v1/vendor/products/{$id}", ['price' => 250])->assertOk();
        $this->assertSame('250.00', Product::find($id)->vendor_price);
        $this->assertSame('300.00', Product::find($id)->price);
    }

    public function test_option_values_store_the_vendor_amount_and_a_marked_up_customer_price(): void
    {
        [$owner, , $category] = $this->restaurantVendor();
        Sanctum::actingAs($owner);

        $id = $this->postJson('/api/v1/vendor/products', [
            'name' => 'Pizza',
            'category_id' => $category->id,
            'vendor_price' => 250,
            'product_type' => 'variable',
            'option_groups' => [[
                'name' => 'Extras',
                'selection_type' => 'multiple',
                'max_select' => 2,
                'options' => [
                    ['name' => 'Cheese', 'vendor_price' => 40],
                    ['name' => 'Olives', 'vendor_price' => 22.10],
                ],
            ]],
        ])->assertCreated()->json('data.id');

        $values = $this->getJson("/api/v1/vendor/products/{$id}")->assertOk()->json('data.variation_options.0.values');
        $cheese = collect($values)->firstWhere('name', 'Cheese');
        $olives = collect($values)->firstWhere('name', 'Olives');
        $this->assertSame('40.00', $cheese['vendor_price_adjustment']);
        $this->assertSame('48.00', $cheese['price_adjustment']);
        // 22.10 x 1.2 = 26.52 -> 27
        $this->assertSame('27.00', $olives['price_adjustment']);

        // Re-saving with the customer price echoed back (older client) keeps the vendor amount.
        $this->putJson("/api/v1/vendor/products/{$id}", ['option_groups' => [[
            'id' => $values[0]['variation_option_id'],
            'name' => 'Extras',
            'selection_type' => 'multiple',
            'max_select' => 2,
            'options' => [
                ['id' => $cheese['id'], 'name' => 'Cheese', 'price_adjustment' => 48],
                ['id' => $olives['id'], 'name' => 'Olives', 'vendor_price' => 25],
            ],
        ]]])->assertOk();

        $values = collect($this->getJson("/api/v1/vendor/products/{$id}")->json('data.variation_options.0.values'));
        $this->assertSame('40.00', $values->firstWhere('name', 'Cheese')['vendor_price_adjustment']);
        $this->assertSame('48.00', $values->firstWhere('name', 'Cheese')['price_adjustment']);
        $this->assertSame('25.00', $values->firstWhere('name', 'Olives')['vendor_price_adjustment']);
        $this->assertSame('30.00', $values->firstWhere('name', 'Olives')['price_adjustment']);

        $customerView = json_encode($this->getJson("/api/v1/food/products/{$id}")->assertOk()->json('data'));
        $this->assertStringNotContainsString('vendor_price_adjustment', $customerView);
    }

    public function test_grocery_price_is_capped_at_mrp_and_vendor_price_cannot_exceed_it(): void
    {
        [$owner, $vendor] = $this->groceryVendor();
        $category = Category::factory()->create(['type' => 'grocery']);
        Sanctum::actingAs($owner);

        $id = $this->postJson('/api/v1/vendor/products', [
            'name' => 'Atta 5kg',
            'category_id' => $category->id,
            'vendor_price' => 95,
            'compare_at_price' => 110,
        ])->assertCreated()
            ->assertJsonPath('data.price', '110.00')
            ->assertJsonPath('data.markup_capped_at_mrp', true)
            ->json('data.id');

        $this->assertSame('95.00', Product::find($id)->vendor_price);

        // Abuse: a vendor price above the MRP is refused.
        $this->postJson('/api/v1/vendor/products', [
            'name' => 'Rice',
            'category_id' => $category->id,
            'vendor_price' => 120,
            'compare_at_price' => 110,
        ])->assertStatus(422)->assertJsonValidationErrors(['compare_at_price'], 'errors');

        // Raising the MRP re-prices the capped item without touching the vendor price.
        $this->putJson("/api/v1/vendor/products/{$id}", ['compare_at_price' => 200])->assertOk();
        $this->assertSame('114.00', Product::find($id)->price);
        $this->assertFalse(Product::find($id)->markup_capped_at_mrp);
    }

    public function test_saving_a_legacy_product_moves_it_onto_the_markup_automatically(): void
    {
        [$owner, $vendor, $category] = $this->restaurantVendor();
        $legacy = $this->legacyProduct($vendor, $category, 150);
        Sanctum::actingAs($owner);

        // Even a save that leaves the vendor price as it was prices the
        // product with the current markup (client rule: automatic).
        $this->putJson("/api/v1/vendor/products/{$legacy->id}", ['vendor_price' => 150, 'name' => 'Renamed'])->assertOk();

        $legacy->refresh();
        $this->assertSame('180.00', $legacy->price);
        $this->assertSame('150.00', $legacy->vendor_price);
        $this->assertSame('20.00', $legacy->markup_rate);

        // Saving again is stable: never marked up twice.
        $this->putJson("/api/v1/vendor/products/{$legacy->id}", ['name' => 'Renamed again'])->assertOk();
        $this->assertSame('180.00', $legacy->fresh()->price);

        // A real price change re-prices from the new vendor price.
        $this->putJson("/api/v1/vendor/products/{$legacy->id}", ['vendor_price' => 160])->assertOk();
        $legacy->refresh();
        $this->assertSame('192.00', $legacy->price);
        $this->assertSame('20.00', $legacy->markup_rate);
    }

    public function test_changing_the_markup_reprices_the_existing_catalogue_automatically(): void
    {
        [, $vendor, $category] = $this->restaurantVendor();
        [, $other] = $this->restaurantVendor();
        $legacy = $this->legacyProduct($vendor, $category, 100);
        $otherProduct = $this->legacyProduct($other, $category, 200);
        Sanctum::actingAs($this->admin());

        $this->putJson('/api/v1/admin/pricing-markup', ['markup_percent' => 25])
            ->assertOk()
            ->assertJsonPath('data.repriced.persisted', true)
            ->assertJsonPath('data.repriced.changed', 2);
        $this->assertSame('125.00', $legacy->fresh()->price);
        $this->assertSame('250.00', $otherProduct->fresh()->price);
        $this->assertDatabaseHas('audit_logs', ['action' => 'pricing.markup.applied']);

        // Commission stacking does not move prices, so nothing is re-priced.
        $this->putJson('/api/v1/admin/pricing-markup', ['markup_stack_commission' => true])
            ->assertOk()
            ->assertJsonPath('data.repriced', null);

        // A vendor override re-prices only that vendor.
        $this->putJson("/api/v1/admin/pricing-markup/vendors/{$vendor->id}", ['price_markup_rate' => 10])
            ->assertOk()
            ->assertJsonPath('data.repriced.changed', 1);
        $this->assertSame('110.00', $legacy->fresh()->price);
        $this->assertSame('250.00', $otherProduct->fresh()->price);

        // Switching the markup off sells at the vendor price again.
        $this->putJson('/api/v1/admin/pricing-markup', ['markup_enabled' => false])->assertOk();
        $this->assertSame('100.00', $legacy->fresh()->price);
        $this->assertNull($legacy->fresh()->markup_rate);
        $this->assertSame('200.00', $otherProduct->fresh()->price);
    }

    public function test_a_markup_change_from_the_generic_settings_editor_also_reprices(): void
    {
        [, $vendor, $category] = $this->restaurantVendor();
        $legacy = $this->legacyProduct($vendor, $category, 100);
        $this->setting('markup_percent', '20');
        $setting = AppSetting::where('key', 'markup_percent')->sole();
        Sanctum::actingAs($this->admin());

        $this->putJson("/api/v1/admin/app-settings/{$setting->id}", ['value' => '30'])->assertOk();

        $this->assertSame('130.00', $legacy->fresh()->price);
        $this->assertSame('30.00', $legacy->fresh()->markup_rate);
    }

    public function test_the_deploy_migration_marks_up_the_existing_catalogue_and_rounds_dark_store_prices(): void
    {
        [, $vendor, $category] = $this->restaurantVendor();
        $legacy = $this->legacyProduct($vendor, $category, 48);
        $grocery = $this->groceryVendor()[1];
        $groceryCategory = Category::factory()->create(['type' => 'grocery']);
        $capped = $this->legacyProduct($grocery, $groceryCategory, 48, 'grocery');
        $capped->forceFill(['compare_at_price' => 55])->save();
        $darkStore = $this->groceryVendor(['is_dark_store' => true])[1];
        $dark = $this->legacyProduct($darkStore, $groceryCategory, 49.75, 'grocery');
        $darkVariant = ProductVariant::create(['product_id' => $dark->id, 'name' => '2 kg', 'sku' => 'DV'.uniqid(), 'price' => 98.60, 'vendor_price' => 90, 'is_active' => true]);
        AppSetting::where('key', 'markup_cap_at_mrp')->delete();

        $migration = require database_path('migrations/2026_11_25_090000_apply_platform_markup_to_catalogue.php');
        $migration->up();

        $this->assertSame('58.00', $legacy->fresh()->price, '48 x 1.2 = 57.60 rounds up to 58');
        $this->assertSame('20.00', $legacy->fresh()->markup_rate);
        $this->assertSame('55.00', $capped->fresh()->price, 'grocery is capped at its MRP by default');
        $this->assertTrue($capped->fresh()->markup_capped_at_mrp);
        $this->assertSame('50.00', $dark->fresh()->price, 'dark store: 49.75 -> 50, no markup');
        $this->assertNull($dark->fresh()->markup_rate);
        $this->assertSame('50.00', $dark->fresh()->vendor_price);
        $this->assertSame('99.00', $darkVariant->fresh()->price);
        $this->assertSame('99.00', $darkVariant->fresh()->vendor_price);
        $this->assertSame('1', AppSetting::where('key', 'markup_cap_at_mrp')->value('value'));

        // Idempotent: a second run changes nothing.
        $migration->up();
        $this->assertSame('58.00', $legacy->fresh()->price);
        $this->assertSame('50.00', $dark->fresh()->price);
        $this->assertSame(0, app(PlatformMarkupService::class)->repriceCatalogue(false)['changed']);
    }

    public function test_the_mrp_cap_can_be_switched_off_to_apply_the_full_markup(): void
    {
        [$owner, $vendor] = $this->groceryVendor();
        $legacy = $this->legacyProduct($vendor, Category::factory()->create(['type' => 'grocery']), 48, 'grocery');
        $legacy->forceFill(['compare_at_price' => 55])->save();
        Sanctum::actingAs($this->admin());

        $this->putJson('/api/v1/admin/pricing-markup', ['markup_cap_at_mrp' => false])
            ->assertOk()
            ->assertJsonPath('data.settings.markup_cap_at_mrp', false);
        $this->assertSame('58.00', $legacy->fresh()->price);
        $this->assertFalse($legacy->fresh()->markup_capped_at_mrp);

        Sanctum::actingAs($owner);
        $this->getJson('/api/v1/vendor/products/pricing')->assertOk()->assertJsonPath('data.mrp_cap', false);

        Sanctum::actingAs($this->admin());
        $this->putJson('/api/v1/admin/pricing-markup', ['markup_cap_at_mrp' => true])->assertOk();
        $this->assertSame('55.00', $legacy->fresh()->price);
        $this->putJson('/api/v1/admin/pricing-markup', ['markup_cap_at_mrp' => 'maybe'])->assertStatus(422);
    }

    public function test_customer_prices_never_carry_paise(): void
    {
        $service = app(PlatformMarkupService::class);
        [, $vendor, $category] = $this->restaurantVendor();
        $darkStore = $this->groceryVendor(['is_dark_store' => true])[1];

        // Markup switched off: the vendor price is rounded with the client rule.
        $this->setting('markup_enabled', '0');
        $off = app(PlatformMarkupService::class);
        $this->assertSame('31.00', $off->productAttributes($vendor, 'food', '30.60')['price']);
        $this->assertSame('30.00', $off->productAttributes($vendor, 'food', '30.50')['price']);
        $this->assertSame('30.50', $off->productAttributes($vendor, 'food', '30.50')['vendor_price']);
        $this->setting('markup_enabled', '1');

        // Dark store: rounded, never above the whole rupee under the MRP.
        $dark = app(PlatformMarkupService::class)->productAttributes($darkStore, 'grocery', '99.75', '99.75');
        $this->assertSame('99.00', $dark['price']);
        $this->assertNull($dark['markup_rate']);

        // A legacy option value with paise is shown as a whole rupee.
        $legacy = $this->legacyProduct($vendor, $category, 100);
        $this->assertSame('11.00', $service->optionCustomerPrice($legacy, '10.75'));

        foreach (['0.01', '83.76', '99.99', '100.43', '1234.56'] as $vendorPrice) {
            $quote = $service->quote($vendorPrice, '20', '1000.40');
            $this->assertSame(0, Money::fromMajor($quote['customer_price'])->paise() % 100, $vendorPrice);
        }
    }

    public function test_dark_store_prices_must_be_whole_rupees_and_keep_the_vendor_price_in_step(): void
    {
        $darkStore = $this->groceryVendor(['is_dark_store' => true])[1];
        $category = Category::factory()->create(['type' => 'grocery']);
        Sanctum::actingAs($this->admin());

        $this->postJson("/api/v1/admin/dark-stores/{$darkStore->id}/products", ['name' => 'Atta 5kg', 'category_id' => $category->id, 'price' => 249.50])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['price'], 'errors');

        $id = $this->postJson("/api/v1/admin/dark-stores/{$darkStore->id}/products", ['name' => 'Atta 5kg', 'category_id' => $category->id, 'price' => 249, 'compare_at_price' => 260])
            ->assertCreated()
            ->json('data.id');
        $product = Product::findOrFail($id);
        $this->assertSame('249.00', $product->price);
        $this->assertSame('249.00', $product->vendor_price);

        $this->putJson("/api/v1/admin/dark-stores/{$darkStore->id}/products/{$id}", ['price' => 255])->assertOk();
        $this->assertSame('255.00', $product->fresh()->vendor_price);

        // A catalogue re-price never moves an admin-set dark-store price.
        app(PlatformMarkupService::class)->applyToCatalogue('test');
        $this->assertSame('255.00', $product->fresh()->price);
        $this->assertNull($product->fresh()->markup_rate);
    }

    public function test_moving_a_legacy_product_onto_markup_reprices_its_existing_options(): void
    {
        [$owner, $vendor, $category] = $this->restaurantVendor();
        $legacy = $this->legacyProduct($vendor, $category, 100);
        $value = $legacy->variationOptions()->create([
            'name' => 'Extras', 'type' => 'checkbox', 'is_required' => false, 'is_multi_select' => true,
            'min_select' => 0, 'max_select' => 2, 'is_active' => true, 'sort_order' => 1,
        ])->values()->create(['name' => 'Cheese', 'price_adjustment' => 40, 'vendor_price_adjustment' => 40, 'is_available' => true, 'sort_order' => 1]);
        $legacy->update(['product_type' => 'variable']);
        Sanctum::actingAs($owner);

        $this->putJson("/api/v1/vendor/products/{$legacy->id}", ['vendor_price' => 110])->assertOk();

        $this->assertSame('132.00', $legacy->fresh()->price);
        $this->assertSame('48.00', $value->fresh()->price_adjustment);
        $this->assertSame('40.00', $value->fresh()->vendor_price_adjustment);
    }

    public function test_markup_switched_off_keeps_the_vendor_price_as_the_customer_price(): void
    {
        $this->setting('markup_enabled', '0');
        [$owner, , $category] = $this->restaurantVendor();
        Sanctum::actingAs($owner);

        $this->postJson('/api/v1/vendor/products', ['name' => 'Tea', 'category_id' => $category->id, 'vendor_price' => 30])
            ->assertCreated()
            ->assertJsonPath('data.price', '30.00')
            ->assertJsonPath('data.markup_rate', null);
    }

    public function test_order_lines_snapshot_prices_and_the_vendor_is_paid_the_vendor_price(): void
    {
        // The platform's 15% food commission must NOT also be charged on
        // markup-priced items.
        CommissionRule::create([
            'name' => 'Food 10%', 'service' => 'food', 'applicable_to' => 'vendor',
            'type' => 'percentage', 'percentage_rate' => 10, 'is_active' => true, 'priority' => 1,
        ]);

        [$order] = $this->deliveredOrder(vendorPrice: 100);
        $order->refresh();

        $item = $order->items()->firstOrFail();
        $this->assertSame('100.00', $item->vendor_unit_price);
        $this->assertSame('120.00', $item->customer_unit_price);
        $this->assertSame('120.00', $item->unit_price);
        $this->assertSame('20.00', $item->markup_amount);
        $this->assertSame('20.00', $item->markup_rate);

        // 4 x 120 = 480 customer; vendor 4 x 100 = 400; markup 80.
        $this->assertSame('480.00', (string) $order->subtotal);
        $this->assertSame(80, (int) $order->commission_fee);
        $this->assertSame(400, (int) $order->net_vendor_payout);
        $this->assertDatabaseHas('commissions', ['source_type' => 'order', 'source_id' => $order->id, 'commission_amount' => 80]);
        $this->assertDatabaseHas('settlement_items', ['source_type' => 'order', 'source_id' => $order->id, 'amount' => 400]);
        $this->assertDatabaseHas('journal_lines', ['account' => 'platform_revenue', 'direction' => 'credit', 'amount' => 80]);

        // The customer's order view never carries the vendor price.
        $customer = User::findOrFail($order->user_id);
        Sanctum::actingAs($customer);
        $payload = json_encode($this->getJson("/api/v1/orders/{$order->id}")->assertOk()->json('data'));
        $this->assertStringNotContainsString('vendor_unit_price', $payload);
        $this->assertStringNotContainsString('markup_amount', $payload);

        $invoice = $this->getJson("/api/v1/orders/{$order->id}/invoice")->assertOk()
            ->assertJsonPath('data.items.0.unit_price', '120.00')
            ->json('data');
        $this->assertStringNotContainsString('vendor_unit_price', json_encode($invoice));
    }

    public function test_coupon_is_borne_by_the_markup_first_and_only_the_excess_by_the_vendor(): void
    {
        [$order] = $this->deliveredOrder(vendorPrice: 100);
        $commissions = app(CommissionService::class);

        $order->update(['discount_amount' => 50]);
        $result = $commissions->calculateForOrder($order);
        $this->assertSame(30.0, $result['commission_amount']);
        $this->assertSame(400.0, $result['net_amount']);

        // A coupon larger than the whole markup: the platform earns nothing
        // and only the excess reduces the vendor's share.
        $order->update(['discount_amount' => 100]);
        $result = $commissions->calculateForOrder($order);
        $this->assertSame(0.0, $result['commission_amount']);
        $this->assertSame(380.0, $result['net_amount']);
        $this->assertSame(2000, $result['breakdown']['vendor_discount_share_paise']);
    }

    public function test_commission_is_stacked_on_markup_items_only_when_configured(): void
    {
        CommissionRule::create([
            'name' => 'Food 10%', 'service' => 'food', 'applicable_to' => 'vendor',
            'type' => 'percentage', 'percentage_rate' => 10, 'is_active' => true, 'priority' => 1,
        ]);
        [$order] = $this->deliveredOrder(vendorPrice: 100);

        $this->setting('markup_stack_commission', '1');
        $result = app(CommissionService::class)->calculateForOrder($order);

        // markup 80 + 10% of the vendor's 400 = 120.
        $this->assertSame(120.0, $result['commission_amount']);
        $this->assertSame(360.0, $result['net_amount']);
    }

    public function test_mixed_order_charges_commission_on_legacy_lines_and_markup_on_the_rest(): void
    {
        CommissionRule::create([
            'name' => 'Food 10%', 'service' => 'food', 'applicable_to' => 'vendor',
            'type' => 'percentage', 'percentage_rate' => 10, 'is_active' => true, 'priority' => 1,
        ]);
        [$order] = $this->deliveredOrder(vendorPrice: 100);

        OrderItem::create([
            'order_id' => $order->id,
            'product_id' => $order->items()->value('product_id'),
            'product_name' => 'Legacy item',
            'unit_price' => 50,
            'price_snapshot' => 50,
            'customer_unit_price' => 50,
            'quantity' => 2,
            'line_total' => 100,
            'status' => 'pending',
        ]);
        $order->update(['subtotal' => 580]);

        $result = app(CommissionService::class)->calculateForOrder($order);

        // Markup 80 on the markup lines + 10% of the legacy 100 = 90.
        $this->assertSame(90.0, $result['commission_amount']);
        $this->assertSame(490.0, $result['net_amount']);
        $this->assertSame(580.0, $result['gross_amount']);
    }

    public function test_legacy_orders_keep_the_configured_commission(): void
    {
        CommissionRule::create([
            'name' => 'Food 10%', 'service' => 'food', 'applicable_to' => 'vendor',
            'type' => 'percentage', 'percentage_rate' => 10, 'is_active' => true, 'priority' => 1,
        ]);
        [$order] = $this->deliveredOrder(vendorPrice: 100, legacy: true);

        $order->refresh();
        $this->assertNull($order->items()->first()->vendor_unit_price);
        $this->assertSame(40, (int) $order->commission_fee);
        $this->assertSame(360, (int) $order->net_vendor_payout);
    }

    public function test_apply_markup_command_dry_run_changes_nothing_and_apply_reprices(): void
    {
        [, $vendor, $category] = $this->restaurantVendor();
        $legacy = $this->legacyProduct($vendor, $category, 100.43);
        $legacy->variationOptions()->create([
            'name' => 'Size', 'type' => 'radio', 'is_required' => false, 'is_multi_select' => false,
            'min_select' => 0, 'max_select' => 1, 'is_active' => true, 'sort_order' => 1,
        ])->values()->create(['name' => 'Large', 'price_adjustment' => 150, 'vendor_price_adjustment' => 150, 'is_available' => true, 'sort_order' => 1]);

        $darkStore = $this->groceryVendor(['is_dark_store' => true])[1];
        $darkProduct = $this->legacyProduct($darkStore, Category::factory()->create(['type' => 'grocery']), 80, 'grocery');

        $this->artisan('pricing:apply-markup', ['--dry-run' => true])
            ->expectsOutputToContain('would change')
            ->assertSuccessful();
        $this->assertSame('100.43', $legacy->fresh()->price);
        $this->assertNull($legacy->fresh()->markup_rate);

        $this->artisan('pricing:apply-markup')->assertSuccessful();

        $legacy->refresh();
        $this->assertSame('121.00', $legacy->price);
        $this->assertSame('100.43', $legacy->vendor_price);
        $this->assertSame('20.00', $legacy->markup_rate);
        $this->assertSame('180.00', $legacy->variationOptions()->first()->values()->first()->price_adjustment);

        // Dark stores are platform-priced and never marked up.
        $this->assertSame('80.00', $darkProduct->fresh()->price);
        $this->assertNull($darkProduct->fresh()->markup_rate);

        // Re-running is a no-op.
        $this->artisan('pricing:apply-markup')->expectsOutputToContain('0 changed')->assertSuccessful();
        $this->assertSame('121.00', $legacy->fresh()->price);
    }

    public function test_apply_markup_command_rejects_bad_options(): void
    {
        $this->artisan('pricing:apply-markup', ['--service' => 'rides'])->assertFailed();
        $this->artisan('pricing:apply-markup', ['--vendor' => 'abc'])->assertFailed();
    }

    public function test_admin_manages_markup_settings_overrides_and_preview(): void
    {
        $admin = $this->admin();
        [, $vendor] = $this->restaurantVendor();
        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/admin/pricing-markup')
            ->assertOk()
            ->assertJsonPath('data.settings.markup_percent', '20.00')
            ->assertJsonPath('data.settings.markup_enabled', true)
            ->assertJsonPath('data.rounding_examples.1', ['calculated' => '100.50', 'customer_price' => '100.00'])
            ->assertJsonPath('data.rounding_examples.2', ['calculated' => '100.51', 'customer_price' => '101.00']);

        $this->putJson('/api/v1/admin/pricing-markup', ['markup_percent' => 25, 'grocery_markup_percent' => 12.5])
            ->assertOk()
            ->assertJsonPath('data.settings.markup_percent', '25.00')
            ->assertJsonPath('data.settings.grocery_markup_percent', '12.50')
            ->assertJsonPath('data.effective.food.rate', '25.00');
        $this->assertTrue(AuditLog::where('action', 'pricing.markup.settings_updated')->exists());

        // Form-encoded switches ("1"/"0") are stored as switches, not rates.
        $this->putJson('/api/v1/admin/pricing-markup', ['markup_enabled' => '0', 'markup_stack_commission' => '1'])
            ->assertOk()
            ->assertJsonPath('data.settings.markup_enabled', false)
            ->assertJsonPath('data.settings.markup_stack_commission', true);
        $this->putJson('/api/v1/admin/pricing-markup', ['markup_enabled' => true, 'markup_stack_commission' => false])->assertOk();

        // Abuse / invalid input.
        $this->putJson('/api/v1/admin/pricing-markup', ['markup_percent' => 150])->assertStatus(422);
        $this->putJson('/api/v1/admin/pricing-markup', ['markup_percent' => -1])->assertStatus(422);
        $this->putJson('/api/v1/admin/pricing-markup', ['markup_percent' => 12.345])->assertStatus(422);
        $this->putJson('/api/v1/admin/pricing-markup', [])->assertStatus(422);

        $this->putJson("/api/v1/admin/pricing-markup/vendors/{$vendor->id}", ['price_markup_rate' => 10])
            ->assertOk()
            ->assertJsonPath('data.price_markup_rate', '10.00')
            ->assertJsonPath('data.effective.source', 'vendor');
        $this->getJson('/api/v1/admin/pricing-markup')->assertJsonPath('data.vendor_overrides.0.vendor_id', $vendor->id);
        $this->putJson("/api/v1/admin/pricing-markup/vendors/{$vendor->id}", ['price_markup_rate' => null])
            ->assertOk()
            ->assertJsonPath('data.price_markup_rate', null);
        $this->putJson('/api/v1/admin/pricing-markup/vendors/999999', ['price_markup_rate' => 5])->assertNotFound();

        $this->getJson('/api/v1/admin/pricing-markup/preview?vendor_price=83.76&rate=20')
            ->assertOk()
            ->assertJsonPath('data.customer_price', '101.00');
        $this->getJson('/api/v1/admin/pricing-markup/preview?vendor_price=95&rate=20&mrp=110&service=grocery')
            ->assertOk()
            ->assertJsonPath('data.customer_price', '110.00')
            ->assertJsonPath('data.capped_at_mrp', true);
        $this->getJson('/api/v1/admin/pricing-markup/preview?vendor_price=-1')->assertStatus(422);
    }

    public function test_admin_apply_endpoint_defaults_to_a_dry_run(): void
    {
        [, $vendor, $category] = $this->restaurantVendor();
        $legacy = $this->legacyProduct($vendor, $category, 100);
        Sanctum::actingAs($this->admin());

        $this->postJson('/api/v1/admin/pricing-markup/apply', [])
            ->assertOk()
            ->assertJsonPath('data.persisted', false)
            ->assertJsonPath('data.changed', 1);
        $this->assertSame('100.00', $legacy->fresh()->price);

        $this->postJson('/api/v1/admin/pricing-markup/apply', ['dry_run' => false])->assertOk()->assertJsonPath('data.persisted', true);
        $this->assertSame('120.00', $legacy->fresh()->price);
    }

    public function test_pricing_endpoints_require_the_pricing_permission(): void
    {
        [$owner, $vendor] = $this->restaurantVendor();

        Sanctum::actingAs($owner);
        $this->getJson('/api/v1/admin/pricing-markup')->assertForbidden();
        $this->putJson("/api/v1/admin/pricing-markup/vendors/{$vendor->id}", ['price_markup_rate' => 0])->assertForbidden();

        Sanctum::actingAs($this->limitedAdmin(['pricing.view']));
        $this->getJson('/api/v1/admin/pricing-markup')->assertOk();
        $this->putJson('/api/v1/admin/pricing-markup', ['markup_percent' => 5])->assertForbidden();
        $this->postJson('/api/v1/admin/pricing-markup/apply', ['dry_run' => false])->assertForbidden();

        Sanctum::actingAs($this->limitedAdmin(['pricing.update']));
        $this->putJson('/api/v1/admin/pricing-markup', ['markup_percent' => 5])->assertOk();
        $this->assertSame('5.00', AppSetting::where('key', 'markup_percent')->value('value'));
    }

    public function test_vendor_reads_the_markup_for_the_customer_price_preview(): void
    {
        [$owner, $vendor] = $this->restaurantVendor();
        $vendor->forceFill(['price_markup_rate' => 17.5])->save();
        Sanctum::actingAs($owner);

        $this->getJson('/api/v1/vendor/products/pricing')
            ->assertOk()
            ->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.service', 'food')
            ->assertJsonPath('data.markup_percent', '17.50');

        $this->setting('markup_enabled', '0');
        $this->getJson('/api/v1/vendor/products/pricing')->assertOk()->assertJsonPath('data.enabled', false);

        Sanctum::actingAs(User::factory()->create(['user_type' => 'customer']));
        $this->getJson('/api/v1/vendor/products/pricing')->assertForbidden();
    }

    public function test_vendor_cannot_set_their_own_markup(): void
    {
        [$owner, $vendor, $category] = $this->restaurantVendor();
        Sanctum::actingAs($owner);

        $id = $this->postJson('/api/v1/vendor/products', [
            'name' => 'Sneaky',
            'category_id' => $category->id,
            'vendor_price' => 100,
            'markup_rate' => 0,
            'price_markup_rate' => 0,
        ])->assertCreated()->json('data.id');

        $this->assertSame('20.00', Product::find($id)->markup_rate);
        $this->assertSame('120.00', Product::find($id)->price);
        $this->assertNull($vendor->fresh()->price_markup_rate);
    }

    public function test_vendor_earnings_show_the_coupon_funded_from_the_markup_as_the_platforms_share(): void
    {
        [$order] = $this->deliveredOrder(vendorPrice: 100);
        $owner = User::findOrFail($order->vendor->user_id);
        Sanctum::actingAs($owner);

        // Finalized (stored commission record): no coupon, the full markup.
        $this->getJson('/api/v1/vendor/earnings/orders')->assertOk()
            ->assertJsonPath('data.0.commission', 80)
            ->assertJsonPath('data.0.payout', 400)
            ->assertJsonPath('data.0.vendor_discount', 0)
            ->assertJsonPath('data.0.adjustment', 0);

        // Not finalized (no commission record yet): recalculated. A ₹50 coupon
        // comes out of the ₹80 markup, so none of it is the vendor's.
        // Commission rows are write-once (a DB trigger refuses deletes on
        // MySQL), so this is a second order that was never finalized.
        [$order] = $this->deliveredOrder(vendorPrice: 100, finalize: false);
        $this->assertDatabaseMissing('commissions', ['source_type' => 'order', 'source_id' => $order->id]);
        Sanctum::actingAs(User::findOrFail($order->vendor->user_id));
        $order->update(['discount_amount' => 50, 'commission_fee' => null, 'net_vendor_payout' => null]);
        $this->getJson('/api/v1/vendor/earnings/orders')->assertOk()
            ->assertJsonPath('data.0.commission', 80)
            ->assertJsonPath('data.0.payout', 400)
            ->assertJsonPath('data.0.vendor_discount', 0)
            ->assertJsonPath('data.0.platform_discount', 50)
            ->assertJsonPath('data.0.adjustment', 0);

        // A ₹100 coupon: the platform funds ₹80 (all its markup), the vendor ₹20.
        $order->update(['discount_amount' => 100]);
        $this->getJson('/api/v1/vendor/earnings/orders')->assertOk()
            ->assertJsonPath('data.0.commission', 80)
            ->assertJsonPath('data.0.payout', 380)
            ->assertJsonPath('data.0.vendor_discount', 20)
            ->assertJsonPath('data.0.platform_discount', 80)
            ->assertJsonPath('data.0.adjustment', 0);
    }

    public function test_vendor_order_list_shows_the_vendor_price_per_line(): void
    {
        [$order] = $this->deliveredOrder(vendorPrice: 100);
        $order->update(['status' => 'PREPARING']);
        Sanctum::actingAs(User::findOrFail($order->vendor->user_id));

        $this->getJson('/api/v1/vendor/orders')->assertOk()
            ->assertJsonPath('data.0.items.0.vendor_unit_price', '100.00')
            ->assertJsonPath('data.0.items.0.unit_price', '120.00');
        $this->getJson("/api/v1/vendor/orders/{$order->id}")->assertOk()
            ->assertJsonPath('data.items.0.vendor_unit_price', '100.00');
    }

    public function test_generic_settings_editor_cannot_store_an_invalid_markup_and_changes_are_audited(): void
    {
        Sanctum::actingAs($this->admin());
        $setting = AppSetting::where('key', 'markup_percent')->firstOrFail();

        $this->putJson("/api/v1/admin/app-settings/{$setting->id}", ['value' => '150'])->assertStatus(422);
        $this->putJson("/api/v1/admin/app-settings/{$setting->id}", ['value' => '-5'])->assertStatus(422);
        $this->putJson("/api/v1/admin/app-settings/{$setting->id}", ['value' => 'abc'])->assertStatus(422);
        $this->assertSame('20', (string) $setting->fresh()->value);

        $this->putJson("/api/v1/admin/app-settings/{$setting->id}", ['value' => '25'])->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'pricing.markup.settings_updated', 'entity_id' => $setting->id]);
        $this->assertSame('25.00', app(PlatformMarkupService::class)->resolveRate(null, 'food')['rate']);
    }

    public function test_an_unusable_stored_rate_falls_back_instead_of_failing(): void
    {
        // e.g. written straight to the table before the validation existed.
        $this->setting('food_markup_percent', '150');
        $this->setting('markup_percent', 'abc');

        $this->assertSame(['rate' => '20.00', 'source' => 'default'], app(PlatformMarkupService::class)->resolveRate(null, 'food'));

        [$owner] = $this->restaurantVendor();
        Sanctum::actingAs($owner);
        $this->getJson('/api/v1/vendor/products/pricing')->assertOk()->assertJsonPath('data.markup_percent', '20.00');
    }

    /**
     * @return array{0: Order, 1: DeliveryPartner}
     */
    /**
     * A delivered order. With $finalize false the order is marked delivered
     * without running delivery finalization, so no commission is booked.
     */
    private function deliveredOrder(float $vendorPrice, bool $legacy = false, bool $finalize = true): array
    {
        [, $vendor, $category] = $this->restaurantVendor(['latitude' => 12.9716, 'longitude' => 77.5946]);
        $vendor->restaurants()->update(['latitude' => 12.9716, 'longitude' => 77.5946]);

        $markup = app(PlatformMarkupService::class);
        $attributes = $legacy
            ? ['price' => $vendorPrice, 'vendor_price' => $vendorPrice]
            : $markup->productAttributes($vendor, 'food', $vendorPrice);

        $product = Product::create(array_merge([
            'vendor_id' => $vendor->id,
            'restaurant_id' => $vendor->restaurants()->value('id'),
            'category_id' => $category->id,
            'name' => 'Burger '.Str::random(5),
            'slug' => 'burger-'.Str::lower(Str::random(8)),
            'type' => 'food',
            'tax_rate' => 5,
            'is_active' => true,
            'is_available' => true,
        ], $attributes));

        $customer = User::factory()->create(['user_type' => 'customer', 'is_active' => true, 'phone' => '91000'.random_int(10000, 99999)]);
        $cart = Cart::create([
            'user_id' => $customer->id, 'cart_type' => 'food', 'vendor_id' => $vendor->id,
            'subtotal' => 0, 'discount' => 0, 'tax' => 0, 'delivery_fee' => 20, 'total' => 0, 'items_count' => 0,
        ]);
        CartItem::create([
            'cart_id' => $cart->id, 'product_id' => $product->id, 'unit_price' => $product->price,
            'quantity' => 4, 'line_total' => round((float) $product->price * 4, 2),
        ]);

        $order = app(OrderService::class)->createOrder($customer, ['order_type' => 'food', 'payment_method' => 'cash_on_delivery']);
        $order->update(['status' => 'READY']);

        $partnerUser = User::factory()->create(['user_type' => 'delivery_partner', 'is_active' => true]);
        $partnerUser->roles()->attach(Role::firstOrCreate(['slug' => 'delivery_partner'], ['name' => 'Delivery Partner']));
        $partner = DeliveryPartner::create([
            'user_id' => $partnerUser->id, 'status' => 'approved', 'service_type' => 'food',
            'is_online' => true, 'is_busy' => false, 'latitude' => 12.9717, 'longitude' => 77.5947, 'last_location_at' => now(),
        ]);

        $delivery = app(DeliveryService::class);
        $order = $delivery->claimOrder($order->fresh(), $partner);
        $delivery->markPickedUp($order, $partner);
        $delivery->markOutForDelivery($order, $partner);
        $delivery->markArrived($order, $partner);
        $order->update([
            'delivery_payment_collected_at' => now(),
            'delivery_payment_collected_via' => 'cash',
            'delivery_payment_settled_at' => now(),
            'delivery_otp_verified_at' => now(),
        ]);
        if ($finalize) {
            $delivery->markDelivered($order, $partner);
        } else {
            DB::table('orders')->where('id', $order->id)->update(['status' => 'DELIVERED', 'delivered_at' => now()]);
        }

        return [$order->fresh(), $partner];
    }

    /**
     * @param  array<string, mixed>  $vendorOverrides
     * @return array{0: User, 1: Vendor, 2: Category}
     */
    private function restaurantVendor(array $vendorOverrides = []): array
    {
        $owner = User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);
        $owner->roles()->attach(Role::where('slug', 'vendor')->firstOrFail());

        $vendor = Vendor::create(array_merge([
            'user_id' => $owner->id,
            'business_name' => 'Kitchen '.Str::random(4),
            'owner_name' => 'Owner',
            'phone' => '98'.random_int(10000000, 99999999),
            'vendor_type' => 'restaurant',
            'status' => 'approved',
            'is_active' => true,
        ], $vendorOverrides));
        Restaurant::create(['vendor_id' => $vendor->id, 'name' => $vendor->business_name, 'slug' => 'kitchen-'.Str::lower(Str::random(6))]);

        return [$owner, $vendor, Category::factory()->create(['type' => 'food'])];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array{0: User, 1: Vendor}
     */
    private function groceryVendor(array $overrides = []): array
    {
        $owner = User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);
        $owner->roles()->attach(Role::where('slug', 'vendor')->firstOrFail());
        $vendor = Vendor::create(array_merge([
            'user_id' => $owner->id,
            'business_name' => 'Mart '.Str::random(4),
            'owner_name' => 'Owner',
            'phone' => '97'.random_int(10000000, 99999999),
            'vendor_type' => 'grocery',
            'status' => 'approved',
            'is_active' => true,
        ], $overrides));
        $vendor->stores()->create(['name' => $vendor->business_name, 'slug' => 'mart-'.Str::lower(Str::random(6))]);

        return [$owner, $vendor];
    }

    /**
     * A product as it exists after the migration: price backfilled as the
     * vendor price, not yet re-priced (markup_rate NULL).
     */
    private function legacyProduct(Vendor $vendor, Category $category, float $price, string $type = 'food'): Product
    {
        return Product::create([
            'vendor_id' => $vendor->id,
            'restaurant_id' => $type === 'food' ? $vendor->restaurants()->value('id') : null,
            'store_id' => $type === 'grocery' ? $vendor->stores()->value('id') : null,
            'category_id' => $category->id,
            'name' => 'Item '.Str::random(5),
            'slug' => 'item-'.Str::lower(Str::random(8)),
            'price' => $price,
            'vendor_price' => $price,
            'type' => $type,
            'is_active' => true,
            'is_available' => true,
        ]);
    }

    private function setting(string $key, ?string $value): void
    {
        AppSetting::updateOrCreate(['key' => $key], ['group' => PlatformMarkupService::GROUP, 'value' => $value, 'type' => 'number', 'is_public' => false]);
    }

    private function admin(): User
    {
        $admin = User::factory()->create(['user_type' => 'admin', 'is_active' => true]);
        $admin->roles()->sync([Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin', 'is_system' => true])->id]);

        return $admin;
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
