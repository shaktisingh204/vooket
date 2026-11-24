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
use App\Models\Zone;
use App\Support\MealTimes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The Food home's time-of-day rail ("Picked for you" / "Suggested for you"):
 * breakfast dishes in the morning, lunch at lunch, evening snacks, dinner at
 * night, from admin-configurable windows and per-dish meal tags.
 */
class MealTimePicksTest extends TestCase
{
    use RefreshDatabase;

    private const TZ = 'Asia/Kolkata';

    private User $customer;

    private Vendor $vendor;

    private Restaurant $restaurant;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.ai.timezone' => self::TZ]);

        $this->customer = User::factory()->create(['user_type' => 'customer', 'is_active' => true]);
        [$this->vendor, $this->restaurant] = $this->kitchen('Sunrise Kitchen');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /* ------------------------------------------------------------------ */
    /* Windows */
    /* ------------------------------------------------------------------ */

    public function test_default_windows_pick_the_meal_and_dinner_wraps_past_midnight(): void
    {
        $expected = [
            '04:59' => 'dinner',
            '05:00' => 'breakfast',
            '10:59' => 'breakfast',
            '11:00' => 'lunch',
            '15:59' => 'lunch',
            '16:00' => 'snacks',
            '18:59' => 'snacks',
            '19:00' => 'dinner',
            '23:59' => 'dinner',
            '00:00' => 'dinner',
            '02:30' => 'dinner',
        ];

        foreach ($expected as $time => $period) {
            $this->assertSame($period, MealTimes::periodAt(Carbon::parse("2026-11-16 {$time}", self::TZ)), $time);
        }

        // The period is read in India time whatever the server clock's zone.
        $this->assertSame('breakfast', MealTimes::periodAt(Carbon::parse('2026-11-16 02:00', 'UTC')));

        $this->assertSame(
            Carbon::parse('2026-11-17 05:00', self::TZ)->toIso8601String(),
            MealTimes::periodEndsAt(Carbon::parse('2026-11-16 23:30', self::TZ))->toIso8601String(),
        );
        $this->assertSame(
            Carbon::parse('2026-11-16 16:00', self::TZ)->toIso8601String(),
            MealTimes::periodEndsAt(Carbon::parse('2026-11-16 13:10', self::TZ))->toIso8601String(),
        );
    }

    public function test_admin_edits_the_windows_and_the_rail_follows_them(): void
    {
        $setting = $this->windowsSetting();
        $headers = $this->adminHeaders();

        $windows = [
            'breakfast' => ['start' => '6:00', 'end' => '10:00'],
            'lunch' => ['start' => '10:00', 'end' => '15:30'],
            'snacks' => ['start' => '15:30', 'end' => '19:30'],
            'dinner' => ['start' => '19:30', 'end' => '01:00'],
        ];

        $this->putJson("/api/v1/admin/app-settings/{$setting->id}", ['value' => json_encode($windows)], $headers)
            ->assertOk();

        $stored = json_decode((string) $setting->fresh()->value, true);
        $this->assertSame('06:00', $stored['breakfast']['start'], 'Times are stored as HH:MM');
        $this->assertSame('lunch', MealTimes::periodAt(Carbon::parse('2026-11-16 10:30', self::TZ)));
        $this->assertSame('dinner', MealTimes::periodAt(Carbon::parse('2026-11-16 00:30', self::TZ)), 'Dinner wraps past midnight');
        // 01:00-06:00 is left uncovered: the most recently started meal holds.
        $this->assertSame('dinner', MealTimes::periodAt(Carbon::parse('2026-11-16 03:00', self::TZ)));

        Carbon::setTestNow(Carbon::parse('2026-11-16 10:30', self::TZ));
        $this->dishes(['Veg Thali', 'Dal Rice Combo', 'Chicken Biryani', 'Masala Dosa']);

        $this->actingAs($this->customer, 'sanctum')
            ->getJson('/api/v1/ai/recommendations?vertical=food')
            ->assertOk()
            ->assertJsonPath('data.meal_period', 'lunch')
            ->assertJsonPath('data.label', 'Lunch picks for right now');
    }

    public function test_invalid_or_overlapping_windows_are_rejected(): void
    {
        $setting = $this->windowsSetting();
        $headers = $this->adminHeaders();
        $before = $setting->value;

        $overlap = MealTimes::DEFAULT_WINDOWS;
        $overlap['lunch'] = ['start' => '10:00', 'end' => '16:00'];
        $this->putJson("/api/v1/admin/app-settings/{$setting->id}", ['value' => $overlap], $headers)
            ->assertStatus(422)
            ->assertJsonFragment(['Breakfast and Lunch overlap at 10:00.']);

        $badTime = MealTimes::DEFAULT_WINDOWS;
        $badTime['snacks'] = ['start' => '25:00', 'end' => '19:00'];
        $this->putJson("/api/v1/admin/app-settings/{$setting->id}", ['value' => $badTime], $headers)
            ->assertStatus(422);

        $missing = MealTimes::DEFAULT_WINDOWS;
        unset($missing['dinner']);
        $this->putJson("/api/v1/admin/app-settings/{$setting->id}", ['value' => $missing], $headers)
            ->assertStatus(422);

        $this->assertSame($before, $setting->fresh()->value);
    }

    /* ------------------------------------------------------------------ */
    /* Strict per-meal rail */
    /* ------------------------------------------------------------------ */

    public function test_morning_rail_shows_only_breakfast_dishes_ranked_by_personal_signals(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-16 08:30', self::TZ));
        [$idli, $dosa, $poha, $upma] = $this->dishes(['Idli Sambar', 'Masala Dosa', 'Poha', 'Upma']);
        [$biryani, $kassa] = $this->dishes(['Mutton Dum Biryani', 'Chicken Kassa']);

        // The customer's own favourite is a dinner dish; others love biryani.
        $this->orderOf($this->customer, [$biryani, $kassa, $poha]);
        $this->orderOf($this->customer, [$biryani, $poha]);
        foreach (User::factory()->count(3)->create() as $other) {
            $this->orderOf($other, [$biryani, $upma]);
        }

        $data = $this->actingAs($this->customer, 'sanctum')
            ->getJson('/api/v1/ai/recommendations?vertical=food')
            ->assertOk()
            ->json('data');

        $ids = collect($data['items'])->pluck('id')->all();
        $this->assertSame('breakfast', $data['meal_period']);
        $this->assertSame('Breakfast', $data['meal_name']);
        $this->assertSame('Breakfast picks for right now', $data['label']);
        $this->assertTrue($data['matched_meal']);
        $this->assertSame($poha->id, $ids[0], 'Personal history ranks within the meal');
        $this->assertEqualsCanonicalizing([$poha->id, $idli->id, $dosa->id, $upma->id], $ids);
        $this->assertNotContains($biryani->id, $ids, 'A dinner favourite never shows at breakfast');
        $this->assertNotContains($kassa->id, $ids);
        $this->assertSame(Carbon::parse('2026-11-16 11:00', self::TZ)->toIso8601String(), $data['period_ends_at']);
    }

    public function test_top_up_uses_popular_dishes_from_the_same_meal_only(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-16 20:00', self::TZ));
        [$paneer, $naan, $noodles] = $this->dishes(['Paneer Butter Masala', 'Butter Naan', 'Veg Hakka Noodles']);
        [$samosa, $idli] = $this->dishes(['Samosa', 'Idli Sambar']);

        // A brand-new customer: only popularity can fill the rail.
        foreach (User::factory()->count(4)->create() as $other) {
            $this->orderOf($other, [$samosa, $idli, $naan]);
        }

        $data = $this->actingAs($this->customer, 'sanctum')
            ->getJson('/api/v1/ai/recommendations?vertical=food&limit=10')
            ->assertOk()
            ->json('data');

        $ids = collect($data['items'])->pluck('id')->all();
        $this->assertSame('dinner', $data['meal_period']);
        $this->assertSame('Dinner picks for right now', $data['label']);
        $this->assertEqualsCanonicalizing([$paneer->id, $naan->id, $noodles->id], $ids);
        $this->assertNotContains($samosa->id, $ids, 'Popular snacks do not top up the dinner rail');
    }

    public function test_too_few_dishes_for_the_meal_falls_back_to_popular_near_you(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-16 17:00', self::TZ));
        [$samosa] = $this->dishes(['Samosa']);
        [$biryani, $thali] = $this->dishes(['Chicken Biryani', 'Veg Thali']);

        $data = $this->actingAs($this->customer, 'sanctum')
            ->getJson('/api/v1/ai/recommendations?vertical=food')
            ->assertOk()
            ->json('data');

        $ids = collect($data['items'])->pluck('id')->all();
        $this->assertSame('snacks', $data['meal_period']);
        $this->assertFalse($data['matched_meal']);
        $this->assertSame('Popular near you', $data['label']);
        $this->assertSame($samosa->id, $ids[0], 'The one snack still leads');
        $this->assertContains($biryani->id, $ids);
        $this->assertContains($thali->id, $ids);
    }

    public function test_veg_mode_still_applies_to_the_meal_rail(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-16 13:00', self::TZ));
        $vegDishes = $this->dishes(['Veg Thali', 'Dal Tadka', 'Jeera Rice']);
        [$chickenThali] = $this->dishes(['Chicken Thali'], ['is_veg' => false]);

        $ids = collect($this->actingAs($this->customer, 'sanctum')
            ->getJson('/api/v1/ai/recommendations?vertical=food&veg=1')
            ->assertOk()
            ->assertJsonPath('data.matched_meal', true)
            ->json('data.items'))->pluck('id')->all();

        $this->assertEqualsCanonicalizing(collect($vegDishes)->pluck('id')->all(), $ids);
        $this->assertNotContains($chickenThali->id, $ids);
    }

    public function test_suggested_for_you_card_names_the_current_meal(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-16 07:30', self::TZ));
        $this->dishes(['Idli Sambar', 'Masala Dosa', 'Poha']);

        $card = collect($this->actingAs($this->customer, 'sanctum')
            ->getJson('/api/v1/ai/suggestions')
            ->assertOk()
            ->json('data'))->firstWhere('type', 'meal_time');

        $this->assertSame('Breakfast time', $card['title']);
        $this->assertSame('Breakfast picks for right now', $card['body']);
        $this->assertSame('breakfast', $card['meal_period']);
        $this->assertTrue($card['matched_meal']);
    }

    /* ------------------------------------------------------------------ */
    /* Tags: inference, vendor and admin */
    /* ------------------------------------------------------------------ */

    public function test_untagged_dishes_are_tagged_from_their_name_and_follow_a_rename(): void
    {
        [$dish] = $this->dishes(['Ghee Podi Idli']);
        $this->assertSame(['breakfast'], $dish->meal_times);
        $this->assertTrue($dish->meal_times_inferred);

        $dish->update(['name' => 'Chicken Kassa']);
        $this->assertSame(['lunch', 'dinner'], $dish->fresh()->meal_times, 'Inferred tags follow a rename');

        $dish->update(['meal_times' => ['dinner']]);
        $dish->update(['name' => 'Chicken Kassa Special']);
        $this->assertSame(['dinner'], $dish->fresh()->meal_times, 'Chosen tags survive a rename');
        $this->assertFalse($dish->fresh()->meal_times_inferred);

        $this->assertSame(['breakfast', 'snacks'], MealTimes::infer('Dahibara Aludum'));
        $this->assertSame(['snacks'], MealTimes::infer('Gupchup (8 pcs)'));
        $this->assertSame(['breakfast'], MealTimes::infer('Puri (4 pcs)', 'Rice, Breads and Desserts'), 'Only explicit meal categories count');
        $this->assertSame(['breakfast'], MealTimes::infer('Mixed Platter', 'Breakfast Specials'));
        $this->assertSame([], MealTimes::infer('Steak Sizzler'), '"tea" never matches inside "steak"');
    }

    public function test_vendor_tags_their_own_dishes_with_validation(): void
    {
        [$vendorUser, $vendor] = $this->vendorAccount();
        $category = Category::factory()->create(['type' => 'food']);
        Sanctum::actingAs($vendorUser);

        $created = $this->postJson('/api/v1/vendor/products', [
            'name' => 'Chicken Kassa',
            'category_id' => $category->id,
            'vendor_price' => 180,
            'meal_times' => ['dinner', 'lunch', 'lunch'],
        ])->assertStatus(422);
        $this->assertArrayHasKey('meal_times.1', $created->json('errors'));

        $id = $this->postJson('/api/v1/vendor/products', [
            'name' => 'Chicken Kassa',
            'category_id' => $category->id,
            'vendor_price' => 180,
            'meal_times' => ['dinner', 'lunch'],
        ])->assertCreated()
            ->assertJsonPath('data.meal_times', ['lunch', 'dinner'])
            ->assertJsonPath('data.meal_times_inferred', false)
            ->json('data.id');

        $this->putJson("/api/v1/vendor/products/{$id}", ['meal_times' => ['brunch']])
            ->assertStatus(422);

        $this->putJson("/api/v1/vendor/products/{$id}", ['meal_times' => ['breakfast']])
            ->assertOk()
            ->assertJsonPath('data.meal_times', ['breakfast']);

        // Clearing the chips hands the dish back to inference.
        $this->putJson("/api/v1/vendor/products/{$id}", ['meal_times' => []])
            ->assertOk()
            ->assertJsonPath('data.meal_times', ['lunch', 'dinner'])
            ->assertJsonPath('data.meal_times_inferred', true);

        // Another vendor's dish cannot be tagged.
        [$foreign] = $this->dishes(['Masala Dosa']);
        $this->putJson("/api/v1/vendor/products/{$foreign->id}", ['meal_times' => ['dinner']])
            ->assertNotFound();
        $this->assertSame(['breakfast'], $foreign->fresh()->meal_times);
    }

    public function test_admin_sets_meal_times_on_a_food_dish_only(): void
    {
        $headers = $this->adminHeaders();
        [$dish] = $this->dishes(['House Special']);
        $this->assertNull($dish->meal_times);

        $this->putJson("/api/v1/admin/products/{$dish->id}/meal-times", ['meal_times' => ['snacks', 'breakfast']], $headers)
            ->assertOk()
            ->assertJsonPath('data.meal_times', ['breakfast', 'snacks'])
            ->assertJsonPath('data.meal_times_inferred', false);

        $this->putJson("/api/v1/admin/products/{$dish->id}/meal-times", ['meal_times' => ['supper']], $headers)
            ->assertStatus(422);

        $grocery = Product::create([
            'vendor_id' => $this->vendor->id,
            'type' => 'grocery',
            'name' => 'Toor Dal 1kg',
            'slug' => 'toor-dal-'.Str::random(5),
            'price' => 120,
        ]);
        $this->putJson("/api/v1/admin/products/{$grocery->id}/meal-times", ['meal_times' => ['lunch']], $headers)
            ->assertStatus(422);
        $this->assertNull($grocery->fresh()->meal_times);
    }

    /* ------------------------------------------------------------------ */
    /* Commands */
    /* ------------------------------------------------------------------ */

    public function test_infer_command_fills_only_empty_dishes_and_is_idempotent(): void
    {
        [$dosa, $kassa, $chosen] = $this->dishes(['Masala Dosa', 'Chicken Kassa', 'Fish Fry']);
        // Rows written before meal tags existed.
        Product::query()->whereKey([$dosa->id, $kassa->id])->toBase()->update(['meal_times' => null, 'meal_times_inferred' => false]);
        $chosen->update(['meal_times' => ['lunch']]);

        $this->artisan('products:infer-meal-times', ['--only-empty' => true])->assertSuccessful();

        $this->assertSame(['breakfast'], $dosa->fresh()->meal_times);
        $this->assertSame(['lunch', 'dinner'], $kassa->fresh()->meal_times);
        $this->assertTrue($kassa->fresh()->meal_times_inferred);
        $this->assertSame(['lunch'], $chosen->fresh()->meal_times, 'Chosen tags are never touched');

        $this->artisan('products:infer-meal-times', ['--only-empty' => true])
            ->expectsOutputToContain('0 updated')
            ->assertSuccessful();
    }

    public function test_demo_dish_update_applies_meal_tags_and_photo_without_resetting_the_dish(): void
    {
        Storage::fake('public');
        $zone = Zone::create(['name' => 'Arjunpur', 'code' => 'BLS-ARJUNPUR', 'city' => 'Balasore', 'is_active' => true]);
        $owner = User::factory()->create(['email' => 'dalma-ghara-soro@demo.vooket.sabnode.com']);
        [$vendor] = $this->kitchen('Dalma Ghara', $owner);
        $kassa = Product::create([
            'vendor_id' => $vendor->id,
            'type' => 'food',
            'name' => 'Chicken Kassa (house)',
            'slug' => 'chicken-kassa',
            'price' => 233,
            'is_available' => false,
            'image' => '/storage/demo/BLS-ARJUNPUR/dishes/chicken-kassa.webp',
        ]);

        $catalog = base_path('database/demo/balasore/catalog.json');
        $run = fn () => $this->artisan('demo:apply-dish-updates', ['zone_code' => $zone->code, '--catalog' => $catalog, '--only' => 'chicken-kassa']);

        $run()->assertSuccessful();

        $fresh = $kassa->fresh();
        $this->assertSame(['lunch', 'dinner'], $fresh->meal_times);
        $this->assertFalse($fresh->meal_times_inferred);
        $this->assertSame('/storage/demo/BLS-ARJUNPUR/dishes/chicken-kassa-curry.webp', $fresh->getRawOriginal('image'));
        Storage::disk('public')->assertExists('demo/BLS-ARJUNPUR/dishes/chicken-kassa-curry.webp');
        $this->assertSame('Chicken Kassa (house)', $fresh->name, 'The vendor\'s own edits stay');
        $this->assertSame('233.00', (string) $fresh->price);
        $this->assertFalse($fresh->manual_available);

        $updatedAt = $fresh->updated_at;
        $run()->expectsOutputToContain('0 dish(es) updated, 1 already up to date')->assertSuccessful();
        $this->assertEquals($updatedAt, $kassa->fresh()->updated_at);
    }

    public function test_demo_dish_update_gives_machha_jhola_its_own_fish_curry_photo(): void
    {
        Storage::fake('public');
        $zone = Zone::create(['name' => 'Arjunpur', 'code' => 'BLS-ARJUNPUR', 'city' => 'Balasore', 'is_active' => true]);
        $owner = User::factory()->create(['email' => 'dalma-ghara-soro@demo.vooket.sabnode.com']);
        [$vendor] = $this->kitchen('Dalma Ghara', $owner);
        $jhola = Product::create([
            'vendor_id' => $vendor->id,
            'type' => 'food',
            'name' => 'Machha Jhola',
            'slug' => 'machha-jhola',
            'price' => 140,
            'is_available' => true,
            // Seeded from the chicken-kassa reuse (fallback-reuse.json).
            'image' => '/storage/demo/BLS-ARJUNPUR/dishes/machha-jhola.webp',
        ]);

        $this->artisan('demo:apply-dish-updates', [
            'zone_code' => $zone->code,
            '--catalog' => base_path('database/demo/balasore/catalog.json'),
            '--only' => 'machha-jhola',
            '--force' => true,
        ])->assertSuccessful();

        $this->assertSame('/storage/demo/BLS-ARJUNPUR/dishes/machha-jhola-curry.webp', $jhola->fresh()->getRawOriginal('image'));
        $stored = Storage::disk('public')->get('demo/BLS-ARJUNPUR/dishes/machha-jhola-curry.webp');
        $this->assertSame(md5_file(base_path('database/demo/balasore/images/dishes/machha-jhola-curry.webp')), md5((string) $stored));

        $credits = collect(json_decode((string) file_get_contents(base_path('database/demo/balasore/CREDITS.json')), true));
        $credit = $credits->firstWhere('file', 'images/dishes/machha-jhola-curry.webp');
        $this->assertNotNull($credit);
        $this->assertSame('CC BY-SA 4.0', $credit['license']);
        $this->assertStringStartsWith('https://commons.wikimedia.org/wiki/File:', $credit['source_url']);
    }

    public function test_demo_catalog_has_several_dishes_for_every_meal(): void
    {
        $catalog = json_decode((string) file_get_contents(base_path('database/demo/balasore/catalog.json')), true);
        $counts = array_fill_keys(MealTimes::PERIODS, 0);

        foreach ($catalog['restaurants'] as $restaurant) {
            foreach ($restaurant['categories'] as $category) {
                foreach ($category['items'] as $item) {
                    $this->assertNotEmpty($item['meal_times'] ?? [], "{$item['key']} has meal tags");
                    $this->assertSame($item['meal_times'], MealTimes::normaliseTags($item['meal_times']), $item['key']);
                    foreach ($item['meal_times'] as $period) {
                        $counts[$period]++;
                    }
                }
            }
        }

        foreach ($counts as $period => $count) {
            $this->assertGreaterThanOrEqual(10, $count, "{$period} has several demo dishes");
        }
    }

    /* ------------------------------------------------------------------ */
    /* Fixtures */
    /* ------------------------------------------------------------------ */

    /**
     * @return array{0: Vendor, 1: Restaurant}
     */
    private function kitchen(string $name, ?User $owner = null): array
    {
        $vendor = Vendor::create([
            'user_id' => ($owner ?? User::factory()->create())->id,
            'business_name' => $name,
            'owner_name' => 'Owner',
            'phone' => '98'.random_int(10000000, 99999999),
            'vendor_type' => 'restaurant',
            'status' => 'approved',
            'is_active' => true,
        ]);
        $restaurant = Restaurant::create([
            'vendor_id' => $vendor->id,
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::random(5),
            'is_open' => true,
        ]);

        return [$vendor, $restaurant];
    }

    /**
     * @param  list<string>  $names
     * @return list<Product>
     */
    private function dishes(array $names, array $overrides = []): array
    {
        return array_map(fn (string $name) => Product::create(array_merge([
            'vendor_id' => $this->vendor->id,
            'restaurant_id' => $this->restaurant->id,
            'type' => 'food',
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::random(5),
            'price' => 150,
            'is_veg' => true,
            'is_active' => true,
            'is_available' => true,
        ], $overrides)), $names);
    }

    /**
     * @param  list<Product>  $products
     */
    private function orderOf(User $user, array $products): void
    {
        $order = Order::create([
            'order_number' => 'ORD_'.Str::upper(Str::random(8)),
            'user_id' => $user->id,
            'vendor_id' => $this->vendor->id,
            'restaurant_id' => $this->restaurant->id,
            'order_type' => 'food',
            'status' => 'DELIVERED',
            'payment_status' => 'PAID',
            'payment_method' => 'cash_on_delivery',
            'subtotal' => 150 * count($products),
            'total_amount' => 150 * count($products),
        ]);

        foreach ($products as $product) {
            OrderItem::create([
                'order_id' => $order->id,
                'product_id' => $product->id,
                'product_name' => $product->name,
                'unit_price' => $product->price,
                'price_snapshot' => $product->price,
                'quantity' => 1,
                'line_total' => $product->price,
            ]);
        }
    }

    /**
     * @return array{0: User, 1: Vendor}
     */
    private function vendorAccount(): array
    {
        $user = User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);
        $user->roles()->attach(Role::firstOrCreate(['slug' => 'vendor'], ['name' => 'Vendor']));
        [$vendor] = $this->kitchen('Own Kitchen', $user);

        return [$user, $vendor];
    }

    private function windowsSetting(): AppSetting
    {
        return AppSetting::where('key', MealTimes::SETTING_KEY)->firstOrFail();
    }

    /**
     * @return array<string, string>
     */
    private function adminHeaders(): array
    {
        $role = Role::updateOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin', 'is_system' => true]);
        $admin = User::create([
            'name' => 'Meal Admin',
            'email' => 'meal-admin@example.com',
            'phone' => '9666666661',
            'password' => Hash::make('secret'),
            'user_type' => 'super_admin',
            'is_active' => true,
        ]);
        $admin->roles()->sync([$role->id]);

        return ['Authorization' => 'Bearer '.$admin->createToken('test')->plainTextToken];
    }
}
