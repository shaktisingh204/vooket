<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use App\Models\Vendor;
use App\Models\Zone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Every Balasore demo dish shows its own licensed photo: the catalog points
 * the dishes that used to share one picture at committed, credited files,
 * demo:apply-dish-updates swaps them in on a seeded zone (food and grocery)
 * without touching vendor / admin uploads, and demo:check-catalog-images
 * fails as soon as two different dishes share a photo again.
 */
class DemoDishPhotosTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Dishes the live audit found sharing byte-identical photos, by outlet
     * account email.
     */
    private const REPHOTOGRAPHED = [
        'madhura-mishtanna-ghara' => ['rasagola', 'chhena-poda', 'chhena-jhili', 'rasabali', 'khaja', 'kachori', 'mixture-namkeen', 'nimki', 'black-forest-cake', 'plum-cake', 'chocolate-pastry', 'pineapple-pastry', 'gulab-jamun'],
        'dalma-ghara-soro' => ['odia-fish-thali', 'dahi-pakhala', 'chhena-poda-slice'],
        'tide-and-tawa-chandipur' => ['kankada-jhola', 'rohu-kalia', 'prawn-biryani', 'steamed-rice'],
        'angithi-tandoor-house' => ['paneer-butter-masala', 'dal-tadka', 'butter-naan', 'lachha-paratha', 'gulab-jamun'],
        'bamboo-wok-express' => ['dragon-chicken', 'mixed-fried-rice'],
        'sambar-sutra-tiffin' => ['paper-roast-dosa'],
        'arjunpur-roll-adda' => ['mango-lassi'],
        'vooket-dark-store-balasore' => ['sunflower-oil', 'panch-phoron'],
    ];

    private const FREE_LICENCES = ['CC0', 'Public domain', 'CC BY 2.0', 'CC BY 3.0', 'CC BY 4.0', 'CC BY-SA 2.0', 'CC BY-SA 3.0', 'CC BY-SA 4.0'];

    private string $fixtureDirectory = '';

    protected function tearDown(): void
    {
        if ($this->fixtureDirectory !== '') {
            File::deleteDirectory($this->fixtureDirectory);
        }

        parent::tearDown();
    }

    public function test_each_rephotographed_dish_points_at_its_own_committed_and_credited_photo(): void
    {
        $catalog = $this->catalog();
        $credits = collect(json_decode((string) file_get_contents(base_path('database/demo/balasore/CREDITS.json')), true))->keyBy('file');
        $images = $this->catalogImages($catalog);
        $hashes = [];

        foreach (self::REPHOTOGRAPHED as $outlet => $keys) {
            foreach ($keys as $key) {
                $image = $images[$outlet][$key] ?? null;
                $this->assertNotNull($image, "{$outlet} lists {$key}");

                $file = base_path('database/demo/balasore/'.$image);
                $this->assertFileExists($file, "{$key}'s photo is committed");
                $this->assertSame([800, 600, IMAGETYPE_WEBP], array_slice((array) getimagesize($file), 0, 3), "{$key} is an 800x600 WebP");
                $hashes[$key] = md5_file($file);

                $credit = $credits->get($image);
                $this->assertNotNull($credit, "{$image} is credited");
                $this->assertContains($credit['license'], self::FREE_LICENCES, "{$image} is freely licensed");
                $this->assertStringStartsWith('https://commons.wikimedia.org/wiki/File:', $credit['source_url']);
                $this->assertNotSame('', trim((string) $credit['creator']));
            }
        }

        $this->assertSame(count($hashes), count(array_unique($hashes)), 'No two of these dishes share a photo');
    }

    public function test_apply_updates_demo_dish_and_grocery_photos_but_keeps_vendor_uploads(): void
    {
        Storage::fake('public');
        $zone = Zone::create(['name' => 'Arjunpur', 'code' => 'BLS-ARJUNPUR', 'city' => 'Balasore', 'is_active' => true]);
        $sweets = $this->vendor('madhura-mishtanna-ghara');
        $store = $this->vendor('vooket-dark-store-balasore');

        // As seeded: the sweets shared the puri photo, the oil the turmeric one.
        $rasagola = $this->product($sweets, 'rasagola', '/storage/demo/BLS-ARJUNPUR/dishes/rasagola.webp');
        $khaja = $this->product($sweets, 'khaja', 'https://newapi.example.test/storage/demo/BLS-ARJUNPUR/dishes/khaja.webp');
        $vendorUpload = 'https://newapi.example.test/storage/products/chhena-poda-from-the-shop.jpg';
        $chhenaPoda = $this->product($sweets, 'chhena-poda', $vendorUpload);
        $oil = $this->product($store, 'sunflower-oil', '/storage/demo/BLS-ARJUNPUR/products/sunflower-oil.webp', 'grocery');

        $run = fn () => $this->artisan('demo:apply-dish-updates', [
            'zone_code' => $zone->code,
            '--catalog' => base_path('database/demo/balasore/catalog.json'),
            '--only' => 'rasagola,khaja,chhena-poda,sunflower-oil',
            '--force' => true,
        ]);

        $run()->expectsOutputToContain('1 vendor/admin image(s) kept')->assertSuccessful();

        $this->assertSame('/storage/demo/BLS-ARJUNPUR/dishes/rasagola-photo.webp', $rasagola->fresh()->getRawOriginal('image'));
        $this->assertSame('/storage/demo/BLS-ARJUNPUR/dishes/khaja-photo.webp', $khaja->fresh()->getRawOriginal('image'));
        $this->assertSame('/storage/demo/BLS-ARJUNPUR/products/sunflower-oil-photo.webp', $oil->fresh()->getRawOriginal('image'));
        $this->assertSame($vendorUpload, $chhenaPoda->fresh()->getRawOriginal('image'), 'A vendor upload is never replaced');

        $this->assertSame(
            md5_file(base_path('database/demo/balasore/images/products/sunflower-oil-photo.webp')),
            md5((string) Storage::disk('public')->get('demo/BLS-ARJUNPUR/products/sunflower-oil-photo.webp')),
        );

        $run()->expectsOutputToContain('0 dish(es) updated, 4 already up to date')->assertSuccessful();
    }

    public function test_check_passes_for_the_committed_demo_catalog(): void
    {
        $this->artisan('demo:check-catalog-images', ['--catalog' => base_path('database/demo/balasore/catalog.json')])
            ->expectsOutputToContain('Every dish has its own photo')
            ->assertSuccessful();
    }

    public function test_check_fails_when_two_dishes_share_a_byte_identical_photo_or_path(): void
    {
        $catalog = $this->fixtureCatalog([
            ['key' => 'rasagola', 'name' => 'Rasagola', 'image' => 'images/dishes/rasagola.webp'],
            ['key' => 'khaja', 'name' => 'Khaja', 'image' => 'images/dishes/khaja.webp'],
            ['key' => 'nimki', 'name' => 'Nimki', 'image' => 'images/dishes/rasagola.webp'],
        ], [
            'images/dishes/rasagola.webp' => 'puri-photo',
            'images/dishes/khaja.webp' => 'puri-photo',
        ]);

        $this->artisan('demo:check-catalog-images', ['--catalog' => $catalog])
            ->expectsOutputToContain('byte-identical files')
            ->expectsOutputToContain('same image path')
            ->assertFailed();
    }

    public function test_check_lets_one_dish_share_its_photo_across_sizes_and_outlets(): void
    {
        $catalog = $this->fixtureCatalog([
            ['key' => 'gulab-jamun', 'name' => 'Gulab Jamun (2 pcs)', 'image' => 'images/dishes/gulab-jamun.webp'],
            ['key' => 'gulab-jamun-4-pcs', 'name' => 'Gulab Jamun (4 pcs)', 'image' => 'images/dishes/gulab-jamun-4.webp'],
            ['key' => 'prawn-biryani', 'name' => 'Prawn Biryani', 'image' => 'images/dishes/prawn-biryani.webp'],
            ['key' => 'prawn-biryani', 'name' => 'Prawn Biryani', 'image' => 'images/dishes/prawn-biryani.webp'],
        ], [
            'images/dishes/gulab-jamun.webp' => 'jamun-photo',
            'images/dishes/gulab-jamun-4.webp' => 'jamun-photo',
            'images/dishes/prawn-biryani.webp' => 'biryani-photo',
        ]);

        $this->artisan('demo:check-catalog-images', ['--catalog' => $catalog])->assertSuccessful();
    }

    /* ------------------------------------------------------------------ */
    /* Fixtures */
    /* ------------------------------------------------------------------ */

    /**
     * @return array<string, mixed>
     */
    private function catalog(): array
    {
        return json_decode((string) file_get_contents(base_path('database/demo/balasore/catalog.json')), true);
    }

    /**
     * @param  array<string, mixed>  $catalog
     * @return array<string, array<string, string>> outlet key => [product key => image]
     */
    private function catalogImages(array $catalog): array
    {
        $images = [];
        foreach ([['restaurants', 'items'], ['stores', 'products']] as [$outlets, $items]) {
            foreach ($catalog[$outlets] as $outlet) {
                foreach ($outlet['categories'] as $category) {
                    foreach ($category[$items] ?? [] as $item) {
                        $images[$outlet['key']][$item['key']] = $item['image'];
                    }
                }
            }
        }

        return $images;
    }

    private function vendor(string $outletKey): Vendor
    {
        return Vendor::create([
            'user_id' => User::factory()->create(['email' => "{$outletKey}@demo.vooket.sabnode.com"])->id,
            'business_name' => $outletKey,
            'owner_name' => 'Owner',
            'phone' => '98'.random_int(10000000, 99999999),
            'vendor_type' => 'restaurant',
            'status' => 'approved',
            'is_active' => true,
        ]);
    }

    private function product(Vendor $vendor, string $slug, string $image, string $type = 'food'): Product
    {
        return Product::create([
            'vendor_id' => $vendor->id,
            'type' => $type,
            'name' => ucwords(str_replace('-', ' ', $slug)),
            'slug' => $slug,
            'price' => 100,
            'is_available' => true,
            'image' => $image,
        ]);
    }

    /**
     * Write a one-restaurant catalog and its image files to a temp directory.
     *
     * @param  array<int, array<string, string>>  $items
     * @param  array<string, string>  $files  relative path => contents
     */
    private function fixtureCatalog(array $items, array $files): string
    {
        $this->fixtureDirectory = sys_get_temp_dir().'/check-catalog-images-'.uniqid();
        foreach ($files as $path => $contents) {
            File::ensureDirectoryExists(dirname($this->fixtureDirectory.'/'.$path));
            File::put($this->fixtureDirectory.'/'.$path, $contents);
        }

        File::put($this->fixtureDirectory.'/catalog.json', (string) json_encode([
            'restaurants' => [['key' => 'sweets', 'name' => 'Sweets', 'categories' => [['name' => 'Sweets', 'items' => $items]]]],
        ]));

        return $this->fixtureDirectory.'/catalog.json';
    }
}
