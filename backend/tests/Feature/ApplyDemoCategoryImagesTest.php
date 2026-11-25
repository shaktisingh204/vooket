<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Zone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ApplyDemoCategoryImagesTest extends TestCase
{
    use RefreshDatabase;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');

        $this->directory = sys_get_temp_dir().'/apply-category-images-'.uniqid();
        File::ensureDirectoryExists($this->directory.'/images/categories/cutout');
        foreach (['biryani', 'desserts', 'food-pizza', 'rolls', 'beverages'] as $slug) {
            File::put($this->directory."/images/categories/cutout/{$slug}.webp", "{$slug}-cutout-bytes");
        }

        Zone::create([
            'name' => 'Balasore Test Zone',
            'code' => 'BLS-TEST',
            'type' => 'multi',
            'country' => 'IN',
            'food_enabled' => true,
            'priority' => 10,
            'is_active' => true,
            'center_latitude' => 21.4942,
            'center_longitude' => 86.9317,
            'radius_km' => 20,
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);

        parent::tearDown();
    }

    public function test_replaces_demo_and_placeholder_images_but_never_admin_uploads(): void
    {
        $biryani = Category::create(['name' => 'Biryani', 'slug' => 'biryani', 'type' => 'food', 'is_active' => true, 'image' => '/storage/demo/BLS-TEST/categories/biryani.webp']);
        $desserts = Category::create(['name' => 'Desserts', 'slug' => 'desserts', 'type' => 'food', 'is_active' => true, 'image' => 'https://picsum.photos/200']);
        $pizza = Category::create(['name' => 'Pizza', 'slug' => 'food-pizza', 'type' => 'food', 'is_active' => true, 'image' => 'https://api.example.test/storage/category-images/admin-upload.png']);
        // Matched by name: the live slug differs from the catalog's.
        $rolls = Category::create(['name' => 'Rolls', 'slug' => 'rolls-2', 'type' => 'food', 'is_active' => true, 'image' => 'https://newapi.example.test/storage/demo/BLS-TEST/dishes/veg-roll.webp']);
        $groceryBeverages = Category::create(['name' => 'Beverages', 'slug' => 'beverages', 'type' => 'grocery', 'is_active' => true, 'image' => null]);

        $this->applyImages()
            ->expectsOutputToContain('admin image kept')
            ->expectsOutputToContain('no such Food category')
            ->assertSuccessful();

        $this->assertSame('/storage/demo/BLS-TEST/categories/cutout/biryani.webp', $biryani->fresh()->getRawOriginal('image'));
        $this->assertSame('/storage/demo/BLS-TEST/categories/cutout/desserts.webp', $desserts->fresh()->getRawOriginal('image'));
        $this->assertSame('/storage/demo/BLS-TEST/categories/cutout/rolls.webp', $rolls->fresh()->getRawOriginal('image'));
        $this->assertSame('https://api.example.test/storage/category-images/admin-upload.png', $pizza->fresh()->getRawOriginal('image'));
        // Never touches another service's category and never creates one.
        $this->assertNull($groceryBeverages->fresh()->getRawOriginal('image'));
        $this->assertSame(0, Category::where('type', 'food')->where('name', 'Beverages')->count());

        Storage::disk('public')->assertExists('demo/BLS-TEST/categories/cutout/biryani.webp');
        $this->assertSame('biryani-cutout-bytes', Storage::disk('public')->get('demo/BLS-TEST/categories/cutout/biryani.webp'));
    }

    public function test_is_idempotent_and_dry_run_writes_nothing(): void
    {
        $biryani = Category::create(['name' => 'Biryani', 'slug' => 'biryani', 'type' => 'food', 'is_active' => true]);

        $this->applyImages(['--dry-run' => true])->expectsOutputToContain('1 category would change')->assertSuccessful();
        $this->assertNull($biryani->fresh()->getRawOriginal('image'));
        Storage::disk('public')->assertMissing('demo/BLS-TEST/categories/cutout/biryani.webp');

        $this->applyImages()->expectsOutputToContain('1 category updated')->assertSuccessful();
        $updatedAt = $biryani->fresh()->updated_at;

        $this->travel(5)->minutes();
        $this->applyImages()->expectsOutputToContain('0 categories updated, 1 already up to date')->assertSuccessful();
        $this->assertEquals($updatedAt, $biryani->fresh()->updated_at);
    }

    public function test_refuses_production_without_force(): void
    {
        $this->app['env'] = 'production';

        $this->applyImages()->assertFailed();
    }

    public function test_the_repository_catalog_ships_a_cutout_for_every_food_category_it_lists(): void
    {
        $directory = base_path('database/demo/balasore');
        $catalog = json_decode((string) file_get_contents($directory.'/catalog.json'), true);
        $credits = collect(json_decode((string) file_get_contents($directory.'/CREDITS.json'), true))->keyBy('file');

        $this->assertNotEmpty($catalog['food_categories']);

        foreach ($catalog['food_categories'] as $entry) {
            $file = $directory.'/'.$entry['image'];
            $this->assertFileExists($file, "{$entry['name']} has no cut-out image");
            $this->assertStringStartsWith('images/categories/cutout/', $entry['image']);
            $this->assertTrue($credits->has($entry['image']), "{$entry['image']} is not credited");

            // A cut-out keeps an alpha channel with transparent corners.
            $image = imagecreatefromwebp($file);
            $this->assertNotFalse($image);
            $alpha = (imagecolorat($image, 0, 0) >> 24) & 0x7F;
            $this->assertSame(127, $alpha, "{$entry['image']} has an opaque background");
        }
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function applyImages(array $options = [])
    {
        $path = $this->directory.'/catalog.json';
        File::put($path, json_encode(['food_categories' => [
            ['name' => 'Biryani', 'slug' => 'biryani', 'image' => 'images/categories/cutout/biryani.webp'],
            ['name' => 'Desserts', 'slug' => 'desserts', 'image' => 'images/categories/cutout/desserts.webp'],
            ['name' => 'Pizza', 'slug' => 'food-pizza', 'image' => 'images/categories/cutout/food-pizza.webp'],
            ['name' => 'Rolls', 'slug' => 'rolls', 'image' => 'images/categories/cutout/rolls.webp'],
            ['name' => 'Beverages', 'slug' => 'food-beverages', 'image' => 'images/categories/cutout/beverages.webp'],
        ]]));

        return $this->artisan('demo:apply-category-images', ['zone_code' => 'BLS-TEST', '--catalog' => $path] + $options);
    }
}
