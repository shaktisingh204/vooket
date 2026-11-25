<?php

namespace Tests\Feature;

use App\Models\Banner;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\User;
use App\Models\Vendor;
use App\Models\Zone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Every Balasore demo dish, product, logo, cover and banner shows its own
 * licensed photo: the catalog points everything that used to borrow another
 * entry's picture at committed, credited files, demo:apply-dish-updates swaps
 * them in on a seeded zone without touching vendor / admin uploads, and
 * demo:check-catalog-images fails as soon as two entries share a photo again
 * (same path, identical bytes or a re-encoded look-alike copy).
 */
class DemoDishPhotosTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Dishes and grocery products that used to show another item's photo
     * (byte-identical or a re-encoded copy, see the old fallback-reuse.json),
     * by outlet key.
     */
    private const REPHOTOGRAPHED = [
        'madhura-mishtanna-ghara' => ['rasagola', 'chhena-poda', 'chhena-jhili', 'rasabali', 'khaja', 'kachori', 'mixture-namkeen', 'nimki', 'black-forest-cake', 'plum-cake', 'chocolate-pastry', 'pineapple-pastry', 'gulab-jamun'],
        'dalma-ghara-soro' => ['odia-fish-thali', 'dahi-pakhala', 'chhena-poda-slice', 'odia-veg-thali', 'odia-chingudi-thali', 'odia-mutton-thali', 'odia-mini-thali', 'pakhala-bhata-combo', 'dalma', 'santula', 'ghanta-tarkari', 'chingudi-malai-curry', 'machha-besara', 'plain-rice'],
        'tide-and-tawa-chandipur' => ['kankada-jhola', 'rohu-kalia', 'prawn-biryani', 'steamed-rice', 'crab-lollipop', 'squid-rings', 'fish-tikka', 'fish-biryani'],
        'angithi-tandoor-house' => ['paneer-butter-masala', 'dal-tadka', 'butter-naan', 'lachha-paratha', 'paneer-tikka', 'kadai-paneer', 'dal-makhani', 'stuffed-kulcha', 'veg-pulao'],
        'bamboo-wok-express' => ['dragon-chicken', 'mixed-fried-rice', 'egg-fried-rice', 'schezwan-fried-rice'],
        'sambar-sutra-tiffin' => ['paper-roast-dosa', 'set-dosa', 'cheese-dosa'],
        'arjunpur-roll-adda' => ['mango-lassi'],
        'vooket-dark-store-balasore' => ['sunflower-oil', 'panch-phoron', 'wheat-atta', 'aloo-bhujia', 'rusk', 'dishwash-bar'],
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

    public function test_no_catalog_image_is_a_reuse_and_every_committed_one_is_credited(): void
    {
        $this->assertSame([], json_decode((string) file_get_contents(base_path('database/demo/balasore/fallback-reuse.json')), true), 'No catalog entry borrows another one\'s photo');

        $credits = collect(json_decode((string) file_get_contents(base_path('database/demo/balasore/CREDITS.json')), true))->keyBy('file');
        preg_match_all('#"(images/[^"]+)"#', (string) file_get_contents(base_path('database/demo/balasore/catalog.json')), $matches);

        foreach (array_unique($matches[1]) as $image) {
            $file = base_path('database/demo/balasore/'.$image);
            if (! is_file($file) || str_starts_with($image, 'images/categories/')) {
                continue;
            }

            $expected = match (true) {
                str_ends_with($image, '-logo-photo.webp') => [400, 400],
                str_ends_with($image, '-cover-photo.webp'), str_starts_with($image, 'images/banners/') => [1200, 600],
                default => [800, 600],
            };
            $this->assertSame([...$expected, IMAGETYPE_WEBP], array_slice((array) getimagesize($file), 0, 3), "{$image} has the catalog's size");

            $credit = $credits->get($image);
            $this->assertNotNull($credit, "{$image} is credited");
            $this->assertContains($credit['license'], self::FREE_LICENCES, "{$image} is freely licensed");
            $this->assertStringStartsWith('https://commons.wikimedia.org/wiki/File:', $credit['source_url']);
        }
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
            ->expectsOutputToContain('has its own photo')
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

    public function test_apply_updates_demo_logos_covers_and_banners_but_keeps_uploads(): void
    {
        Storage::fake('public');
        $zone = Zone::create(['name' => 'Arjunpur', 'code' => 'BLS-ARJUNPUR', 'city' => 'Balasore', 'is_active' => true]);
        $vendor = $this->vendor('tide-and-tawa-chandipur');
        $vendorCover = 'https://newapi.example.test/storage/vendor-images/our-own-cover.jpg';
        $vendor->forceFill(['logo' => '/storage/demo/BLS-ARJUNPUR/restaurants/tide-and-tawa-chandipur-logo.webp', 'cover_image' => $vendorCover])->save();
        $restaurant = Restaurant::create([
            'vendor_id' => $vendor->id,
            'name' => 'Tide & Tawa Seafood Kitchen',
            'slug' => 'tide-and-tawa-test',
            'is_open' => true,
            'logo' => '/storage/demo/BLS-ARJUNPUR/restaurants/tide-and-tawa-chandipur-logo.webp',
            'cover_image' => 'https://newapi.example.test/storage/demo/BLS-ARJUNPUR/restaurants/tide-and-tawa-chandipur-cover.webp',
        ]);
        $demoBanner = Banner::create(['title' => 'Fresh Catch from Chandipur', 'service' => 'food', 'image' => '/storage/demo/BLS-ARJUNPUR/banners/chandipur-fresh-catch.webp']);
        $adminImage = 'https://newapi.example.test/storage/banner-images/monsoon-offer.jpg';
        $adminBanner = Banner::create(['title' => 'Odia Thali Week', 'service' => 'food', 'image' => $adminImage]);

        $run = fn () => $this->artisan('demo:apply-dish-updates', [
            'zone_code' => $zone->code,
            '--catalog' => base_path('database/demo/balasore/catalog.json'),
            '--only' => 'tide-and-tawa-chandipur,fresh-catch-from-chandipur,odia-thali-week',
            '--force' => true,
        ]);

        $run()->expectsOutputToContain('3 outlet logo/cover and 1 banner image(s) updated')->assertSuccessful();

        $logo = '/storage/demo/BLS-ARJUNPUR/restaurants/tide-and-tawa-chandipur-logo-photo.webp';
        $cover = '/storage/demo/BLS-ARJUNPUR/restaurants/tide-and-tawa-chandipur-cover-photo.webp';
        $this->assertSame($logo, $vendor->fresh()->getRawOriginal('logo'));
        $this->assertSame($vendorCover, $vendor->fresh()->getRawOriginal('cover_image'), 'A vendor upload is never replaced');
        $this->assertSame($logo, $restaurant->fresh()->getRawOriginal('logo'));
        $this->assertSame($cover, $restaurant->fresh()->getRawOriginal('cover_image'));
        $this->assertSame('/storage/demo/BLS-ARJUNPUR/banners/chandipur-fresh-catch-photo.webp', $demoBanner->fresh()->getRawOriginal('image'));
        $this->assertSame($adminImage, $adminBanner->fresh()->getRawOriginal('image'), 'An admin banner upload is never replaced');
        Storage::disk('public')->assertExists('demo/BLS-ARJUNPUR/restaurants/tide-and-tawa-chandipur-cover-photo.webp');

        $run()->expectsOutputToContain('0 outlet logo/cover and 0 banner image(s) updated')->assertSuccessful();
    }

    public function test_check_flags_a_re_encoded_resized_copy_of_another_photo(): void
    {
        $photo = $this->pattern(800, 600, 7, 'webp');
        $files = [
            'images/dishes/prawn-pakoda.webp' => $photo,
            'images/dishes/squid-rings.webp' => $this->reencoded($photo, 640, 480),
            'images/dishes/fish-tikka.webp' => $this->pattern(800, 600, 11, 'webp'),
        ];

        $catalog = $this->fixtureCatalog([
            ['key' => 'prawn-pakoda', 'name' => 'Prawn Pakoda', 'image' => 'images/dishes/prawn-pakoda.webp'],
            ['key' => 'squid-rings', 'name' => 'Squid Rings', 'image' => 'images/dishes/squid-rings.webp'],
            ['key' => 'fish-tikka', 'name' => 'Fish Tikka', 'image' => 'images/dishes/fish-tikka.webp'],
        ], $files);

        $this->artisan('demo:check-catalog-images', ['--catalog' => $catalog])
            ->expectsOutputToContain('look-alike copies')
            ->expectsOutputToContain('1 image(s) are shared')
            ->assertFailed();
    }

    public function test_check_compares_logos_covers_and_banners_with_dishes(): void
    {
        $photo = $this->pattern(1200, 600, 5, 'webp');
        $catalog = $this->fixtureCatalog([
            ['key' => 'prawn-pakoda', 'name' => 'Prawn Pakoda', 'image' => 'images/dishes/prawn-pakoda.webp'],
        ], [
            'images/dishes/prawn-pakoda.webp' => $this->reencoded($photo, 800, 400),
            'images/restaurants/sweets-cover.webp' => $photo,
            'images/banners/fresh-catch.webp' => $this->pattern(1200, 600, 13, 'webp'),
        ], [
            'cover' => 'images/restaurants/sweets-cover.webp',
        ], [
            ['title' => 'Fresh Catch', 'image' => 'images/banners/fresh-catch.webp'],
        ]);

        // Only the cover and the dish can collide: the banner is a different picture.
        $this->artisan('demo:check-catalog-images', ['--catalog' => $catalog])
            ->expectsOutputToContain('look-alike copies')
            ->expectsOutputToContain('1 image(s) are shared')
            ->assertFailed();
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
     * @param  array<string, string>  $outlet  extra restaurant fields (logo, cover)
     * @param  array<int, array<string, string>>  $banners
     */
    private function fixtureCatalog(array $items, array $files, array $outlet = [], array $banners = []): string
    {
        $this->fixtureDirectory = sys_get_temp_dir().'/check-catalog-images-'.uniqid();
        foreach ($files as $path => $contents) {
            File::ensureDirectoryExists(dirname($this->fixtureDirectory.'/'.$path));
            File::put($this->fixtureDirectory.'/'.$path, $contents);
        }

        File::put($this->fixtureDirectory.'/catalog.json', (string) json_encode([
            'restaurants' => [['key' => 'sweets', 'name' => 'Sweets', 'categories' => [['name' => 'Sweets', 'items' => $items]]] + $outlet],
            'banners' => $banners,
        ]));

        return $this->fixtureDirectory.'/catalog.json';
    }

    /**
     * A deterministic synthetic "photo": soft blocks of colour seeded by $seed.
     */
    private function pattern(int $width, int $height, int $seed, string $format): string
    {
        mt_srand($seed);
        $image = imagecreatetruecolor($width, $height);
        for ($i = 0; $i < 40; $i++) {
            $colour = (int) imagecolorallocate($image, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255));
            $x = mt_rand(0, $width);
            $y = mt_rand(0, $height);
            imagefilledellipse($image, $x, $y, mt_rand($width / 8, $width / 2), mt_rand($height / 8, $height / 2), $colour);
        }
        mt_srand();

        return $this->encode($image, $format);
    }

    /**
     * The same picture resized and saved again as a lower-quality JPEG.
     */
    private function reencoded(string $contents, int $width, int $height): string
    {
        $source = imagecreatefromstring($contents);
        $copy = imagecreatetruecolor($width, $height);
        imagecopyresampled($copy, $source, 0, 0, 0, 0, $width, $height, imagesx($source), imagesy($source));

        return $this->encode($copy, 'jpeg');
    }

    private function encode(\GdImage $image, string $format): string
    {
        ob_start();
        $format === 'jpeg' ? imagejpeg($image, null, 60) : imagewebp($image, null, 80);

        return (string) ob_get_clean();
    }
}
