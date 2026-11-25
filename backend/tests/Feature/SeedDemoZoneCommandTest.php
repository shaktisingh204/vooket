<?php

namespace Tests\Feature;

use App\Models\Banner;
use App\Models\Category;
use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Models\Inventory;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Models\VariationOption;
use App\Models\VehicleType;
use App\Models\Vendor;
use App\Models\Zone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SeedDemoZoneCommandTest extends TestCase
{
    use RefreshDatabase;

    private const CENTER = ['lat' => 21.4942, 'lng' => 86.9317];

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().'/seed-demo-zone-'.uniqid();
        File::ensureDirectoryExists($this->directory.'/images/dishes');
        File::ensureDirectoryExists($this->directory.'/images/restaurants');
        File::put($this->directory.'/images/dishes/dalma.webp', 'dalma-image-bytes');
        File::put($this->directory.'/images/restaurants/odia-rasoi-logo.webp', 'logo-bytes');

        foreach (['vendor' => 'Vendor', 'delivery_partner' => 'Delivery Partner', 'driver' => 'Driver'] as $slug => $name) {
            Role::firstOrCreate(['slug' => $slug], ['name' => $name]);
        }

        VehicleType::factory()->create(['name' => 'Auto', 'code' => 'auto']);

        Zone::create([
            'name' => 'Balasore Test Zone',
            'code' => 'BLS-TEST',
            'type' => 'multi',
            'city' => 'Balasore',
            'country' => 'IN',
            'food_enabled' => true,
            'grocery_enabled' => true,
            'ride_enabled' => true,
            'priority' => 10,
            'is_active' => true,
            'center_latitude' => self::CENTER['lat'],
            'center_longitude' => self::CENTER['lng'],
            'radius_km' => 20,
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);

        parent::tearDown();
    }

    public function test_seeds_approved_vendors_catalog_fleet_and_banners_with_random_passwords(): void
    {
        Storage::fake('public');

        $this->runCommand($this->catalog())
            ->expectsOutputToContain('Image missing')
            ->expectsOutputToContain('odia-rasoi@demo.vooket.sabnode.com')
            ->assertSuccessful();

        $restaurantVendor = Vendor::where('email', 'odia-rasoi@demo.vooket.sabnode.com')->firstOrFail();
        $this->assertSame('approved', $restaurantVendor->status);
        $this->assertEquals(15, $restaurantVendor->commission_rate);
        $this->assertSame(Zone::where('code', 'BLS-TEST')->value('id'), $restaurantVendor->zone_id);

        $restaurant = $restaurantVendor->restaurants()->sole();
        $this->assertTrue($restaurant->is_open);
        $this->assertTrue($restaurant->is_veg);
        $this->assertEquals(21.4950, (float) $restaurant->latitude);
        $this->assertSame('11:00', $restaurant->opening_hours[3]['open']);
        $this->assertSame(350, $restaurant->meta['cost_for_two']);
        $this->assertSame('/storage/demo/BLS-TEST/restaurants/odia-rasoi-logo.webp', $restaurant->getRawOriginal('logo'));

        $dalma = Product::where('slug', 'dalma')->firstOrFail();
        $this->assertSame($restaurant->id, $dalma->restaurant_id);
        $this->assertSame('/storage/demo/BLS-TEST/dishes/dalma.webp', $dalma->getRawOriginal('image'));
        $this->assertSame(config('filesystems.disks.public.url').'/demo/BLS-TEST/dishes/dalma.webp', $dalma->image);
        Storage::disk('public')->assertExists('demo/BLS-TEST/dishes/dalma.webp');
        $this->assertSame('variable', $dalma->product_type);

        $this->assertEquals(168, (float) $dalma->price, 'Seeded dish prices carry the 20% markup (140 -> 168).');
        $this->assertEquals(140, (float) $dalma->vendor_price);
        $group = VariationOption::where('product_id', $dalma->id)->with('values')->sole();
        $this->assertEquals([24, 12], $group->values->sortBy('sort_order')->pluck('price_adjustment')->map(fn ($p) => (float) $p)->all());
        $this->assertTrue($group->is_multi_select);
        $this->assertSame(['Ghee', 'Papad'], $group->values->sortBy('sort_order')->pluck('name')->all());

        $storeVendor = Vendor::where('email', 'arjunpur-hub@demo.vooket.sabnode.com')->firstOrFail();
        $this->assertEquals(10, $storeVendor->commission_rate);
        $this->assertTrue($storeVendor->is_dark_store);
        $this->assertTrue($storeVendor->stores()->sole()->is_dark_store);

        $rice = Product::where('slug', 'basmati-rice-1kg')->firstOrFail();
        $this->assertSame('grocery', $rice->type);
        $this->assertEquals(120, (float) $rice->compare_at_price);
        // Dark store: platform-priced, never marked up.
        $this->assertEquals(105, (float) $rice->price);
        $this->assertNull($rice->markup_rate);
        $this->assertNull($rice->getRawOriginal('image'));
        $inventory = Inventory::where('product_id', $rice->id)->sole();
        $this->assertSame(40, $inventory->quantity);
        $this->assertSame(10, $inventory->low_stock_threshold);
        $this->assertSame('grocery', Category::findOrFail($rice->category_id)->type);

        $partner = DeliveryPartner::whereHas('user', fn ($q) => $q->where('email', 'ravi@demo.vooket.sabnode.com'))->sole();
        $this->assertSame('approved', $partner->status);
        $this->assertTrue($partner->is_online);
        $this->assertSame(['food', 'grocery'], $partner->service_types);
        $this->assertNotNull($partner->current_zone_id);
        $this->assertNotNull($partner->last_location_at);

        $driver = Driver::whereHas('user', fn ($q) => $q->where('email', 'sanjay@demo.vooket.sabnode.com'))->sole();
        $this->assertSame('approved', $driver->status);
        $this->assertTrue($driver->is_verified);
        $this->assertTrue($driver->is_online);
        $this->assertSame(VehicleType::where('code', 'auto')->value('id'), $driver->vehicle_type_id);
        $this->assertSame('approved', $driver->vehicles()->sole()->status);

        $this->assertSame(0, Banner::count(), 'A banner without an image is skipped.');

        foreach (User::whereIn('user_type', ['vendor', 'delivery_partner', 'driver'])->get() as $user) {
            $this->assertFalse(Hash::check('password', $user->password));
            $this->assertTrue($user->hasRole($user->user_type));
        }
    }

    public function test_rerun_updates_records_without_duplicating_or_changing_passwords(): void
    {
        Storage::fake('public');
        $this->runCommand($this->catalog())->assertSuccessful();
        $passwordHash = User::where('email', 'ravi@demo.vooket.sabnode.com')->value('password');
        $counts = $this->counts();

        $catalog = $this->catalog();
        $catalog['restaurants'][0]['categories'][0]['items'][0]['price'] = 155;

        $this->runCommand($catalog)
            ->expectsOutputToContain('(unchanged; use --reset-passwords)')
            ->assertSuccessful();

        $this->assertSame($counts, $this->counts());
        // The catalog price is the restaurant's own price; customers see it
        // with the platform markup (155 x 1.2 = 186), and a re-run never
        // marks it up twice.
        $dalma = Product::where('slug', 'dalma')->sole();
        $this->assertEquals(186, (float) $dalma->price);
        $this->assertEquals(155, (float) $dalma->vendor_price);
        $this->assertSame('20.00', $dalma->markup_rate);
        $this->assertSame($passwordHash, User::where('email', 'ravi@demo.vooket.sabnode.com')->value('password'));
    }

    public function test_rerun_never_overwrites_a_vendor_or_admin_upload(): void
    {
        Storage::fake('public');
        File::ensureDirectoryExists($this->directory.'/images/banners');
        File::put($this->directory.'/images/banners/odia-thali.webp', 'banner-bytes');
        $this->runCommand($this->catalog())->assertSuccessful();

        $dalma = Product::where('slug', 'dalma')->sole();
        $vendor = Vendor::where('email', $this->catalog()['restaurants'][0]['email'])->sole();
        $banner = Banner::where('title', 'Odia thalis near you')->sole();
        $this->assertSame('/storage/demo/BLS-TEST/dishes/dalma.webp', $dalma->getRawOriginal('image'));

        $dalma->forceFill(['image' => '/storage/products/our-dalma.jpg'])->save();
        $vendor->forceFill(['logo' => 'https://api.example.test/storage/vendor-images/our-logo.png'])->save();
        $banner->forceFill(['image' => 'https://api.example.test/storage/banner-images/admin.jpg'])->save();

        $this->runCommand($this->catalog())->assertSuccessful();

        $this->assertSame('/storage/products/our-dalma.jpg', $dalma->fresh()->getRawOriginal('image'));
        $this->assertSame('https://api.example.test/storage/vendor-images/our-logo.png', $vendor->fresh()->getRawOriginal('logo'));
        $this->assertSame('https://api.example.test/storage/banner-images/admin.jpg', $banner->fresh()->getRawOriginal('image'));
    }

    public function test_production_is_refused_without_force(): void
    {
        Storage::fake('public');
        $this->app['env'] = 'production';

        $this->runCommand($this->catalog())
            ->expectsOutputToContain('Refusing to seed demo data in production')
            ->assertFailed();

        $this->assertSame(0, Vendor::count());

        $this->runCommand($this->catalog(), ['--force' => true])->assertSuccessful();

        $this->assertSame(2, Vendor::count());
    }

    public function test_warns_when_coordinates_fall_outside_the_zone(): void
    {
        Storage::fake('public');
        $catalog = $this->catalog();
        $catalog['restaurants'][0]['latitude'] = 26.9124;
        $catalog['restaurants'][0]['longitude'] = 75.7873;

        $this->runCommand($catalog)
            ->expectsOutputToContain('restaurant odia-rasoi at 26.9124,75.7873 is outside zone BLS-TEST')
            ->assertSuccessful();
    }

    public function test_attaches_licensed_images_to_food_categories_without_replacing_admin_uploads(): void
    {
        Storage::fake('public');
        File::ensureDirectoryExists($this->directory.'/images/categories');
        File::put($this->directory.'/images/categories/biryani.webp', 'biryani-bytes');
        File::put($this->directory.'/images/categories/desserts.webp', 'desserts-bytes');
        File::put($this->directory.'/images/categories/food-pizza.webp', 'pizza-bytes');

        $biryani = Category::create(['name' => 'Biryani', 'slug' => 'biryani', 'type' => 'food', 'is_active' => true]);
        $desserts = Category::create(['name' => 'Desserts', 'slug' => 'desserts', 'type' => 'food', 'is_active' => true, 'image' => 'https://picsum.photos/200']);
        $pizza = Category::create(['name' => 'Pizza', 'slug' => 'food-pizza', 'type' => 'food', 'is_active' => true, 'image' => '/storage/category-images/admin-upload.webp']);

        $catalog = $this->catalog();
        $catalog['food_categories'] = [
            ['name' => 'Biryani', 'slug' => 'biryani', 'image' => 'images/categories/biryani.webp'],
            ['name' => 'Desserts', 'slug' => 'desserts', 'image' => 'images/categories/desserts.webp'],
            ['name' => 'Pizza', 'slug' => 'food-pizza', 'image' => 'images/categories/food-pizza.webp'],
        ];

        $this->runCommand($catalog)->assertSuccessful();

        $this->assertSame('/storage/demo/BLS-TEST/categories/biryani.webp', $biryani->fresh()->getRawOriginal('image'));
        $this->assertSame('/storage/demo/BLS-TEST/categories/desserts.webp', $desserts->fresh()->getRawOriginal('image'));
        $this->assertSame('/storage/category-images/admin-upload.webp', $pizza->fresh()->getRawOriginal('image'));
        Storage::disk('public')->assertExists('demo/BLS-TEST/categories/biryani.webp');
    }

    /**
     * @param  array<string, mixed>  $catalog
     * @param  array<string, mixed>  $options
     */
    private function runCommand(array $catalog, array $options = [])
    {
        $path = $this->directory.'/catalog.json';
        File::put($path, json_encode($catalog));

        return $this->artisan('demo:seed-zone', ['zone_code' => 'BLS-TEST', '--catalog' => $path] + $options);
    }

    /**
     * @return array<string, int>
     */
    private function counts(): array
    {
        return [
            'users' => User::count(),
            'vendors' => Vendor::count(),
            'products' => Product::count(),
            'option_groups' => VariationOption::count(),
            'inventories' => Inventory::count(),
            'categories' => Category::count(),
            'partners' => DeliveryPartner::count(),
            'drivers' => Driver::count(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function catalog(): array
    {
        return [
            'zone_code' => 'BLS-TEST',
            'restaurants' => [[
                'key' => 'odia-rasoi',
                'name' => 'Odia Rasoi',
                'owner_name' => 'Prakash Das',
                'phone' => '9000001001',
                'email' => 'odia-rasoi@demo.vooket.sabnode.com',
                'address' => 'Station Road',
                'locality' => 'Arjunpur',
                'pincode' => '756001',
                'latitude' => 21.4950,
                'longitude' => 86.9320,
                'cuisines' => ['Odia', 'North Indian'],
                'description' => 'Home-style Odia thalis',
                'avg_prep_time_min' => 20,
                'opens_at' => '11:00',
                'closes_at' => '23:00',
                'is_pure_veg' => true,
                'cost_for_two' => 350,
                'rating' => 4.4,
                'logo' => 'images/restaurants/odia-rasoi-logo.webp',
                'cover' => 'images/restaurants/odia-rasoi-cover.webp',
                'categories' => [[
                    'name' => 'Odia Specials',
                    'items' => [[
                        'key' => 'dalma',
                        'name' => 'Dalma',
                        'description' => 'Lentils with vegetables',
                        'price' => 140,
                        'is_veg' => true,
                        'is_bestseller' => true,
                        'image' => 'images/dishes/dalma.webp',
                        'addons' => [[
                            'group' => 'Extras',
                            'required' => false,
                            'max' => 2,
                            'options' => [['name' => 'Ghee', 'price' => 20], ['name' => 'Papad', 'price' => 10]],
                        ]],
                    ]],
                ]],
            ]],
            'stores' => [[
                'key' => 'arjunpur-hub',
                'name' => 'Arjunpur Hub',
                'owner_name' => 'Meena Sahu',
                'phone' => '9000001002',
                'email' => 'arjunpur-hub@demo.vooket.sabnode.com',
                'address' => 'Arjunpur Chowk',
                'locality' => 'Arjunpur',
                'pincode' => '756001',
                'latitude' => 21.4930,
                'longitude' => 86.9300,
                'description' => 'Groceries in minutes',
                'opens_at' => '07:00',
                'closes_at' => '23:00',
                'rating' => 4.3,
                'is_dark_store' => true,
                'logo' => 'images/stores/arjunpur-hub-logo.webp',
                'cover' => 'images/stores/arjunpur-hub-cover.webp',
                'categories' => [[
                    'name' => 'Rice & Grains',
                    'image' => 'images/grocery-categories/rice.webp',
                    'products' => [[
                        'key' => 'basmati-rice-1kg',
                        'name' => 'Basmati Rice',
                        'unit' => '1 kg',
                        'mrp' => 120,
                        'price' => 105,
                        'stock' => 40,
                        'image' => 'images/products/basmati-rice-1kg.webp',
                    ]],
                ]],
            ]],
            'partners' => [[
                'name' => 'Ravi Behera',
                'phone' => '9000002001',
                'email' => 'ravi@demo.vooket.sabnode.com',
                'vehicle_type' => 'bike',
                'service_types' => ['food', 'grocery'],
                'latitude' => 21.4945,
                'longitude' => 86.9310,
            ]],
            'drivers' => [[
                'name' => 'Sanjay Nayak',
                'phone' => '9000003001',
                'email' => 'sanjay@demo.vooket.sabnode.com',
                'vehicle_type_id' => 2,
                'vehicle_number' => 'OD01AB1234',
                'vehicle_model' => 'Bajaj RE',
                'latitude' => 21.4960,
                'longitude' => 86.9330,
            ]],
            'banners' => [[
                'title' => 'Odia thalis near you',
                'subtitle' => 'Fresh from Arjunpur kitchens',
                'image' => 'images/banners/odia-thali.webp',
                'target' => 'food',
            ]],
        ];
    }
}
