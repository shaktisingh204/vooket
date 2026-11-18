<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Support\MediaUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MediaUrlResolutionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.url' => 'https://api.example.test',
            'filesystems.disks.public.url' => 'https://api.example.test/storage',
            'filesystems.media_rewrite_hosts' => ['old-api.example.test'],
        ]);
    }

    public function test_seeded_localhost_storage_urls_are_served_from_app_url(): void
    {
        $category = Category::factory()->create([
            'type' => 'grocery',
            'image' => 'http://localhost:8001/storage/category-images/chips.png',
            'navigation_icon' => '/storage/category-navigation-icons/chips.png',
        ]);

        $this->assertSame('https://api.example.test/storage/category-images/chips.png', $category->fresh()->image);
        $this->assertSame('https://api.example.test/storage/category-navigation-icons/chips.png', $category->fresh()->navigation_icon);

        // The raw column is untouched: rewriting happens at read time only.
        $this->assertSame(
            'http://localhost:8001/storage/category-images/chips.png',
            $category->fresh()->getRawOriginal('image'),
        );

        $this->getJson('/api/v1/discovery/categories?type=grocery')
            ->assertOk()
            ->assertDontSee('localhost:8001', false);
    }

    public function test_resolution_rewrites_only_known_hosts_and_is_idempotent(): void
    {
        $this->assertSame('https://api.example.test/storage/a.png', MediaUrl::resolve('http://127.0.0.1:8000/storage/a.png'));
        $this->assertSame('https://api.example.test/storage/a.png?v=2', MediaUrl::resolve('https://old-api.example.test/storage/a.png?v=2'));
        $this->assertSame('https://api.example.test/storage/a.png', MediaUrl::resolve('storage/a.png'));
        $this->assertSame('https://api.example.test/storage/a.png', MediaUrl::resolve('https://api.example.test/storage/a.png'));
        $this->assertSame(
            MediaUrl::resolve('http://localhost/storage/a.png'),
            MediaUrl::resolve(MediaUrl::resolve('http://localhost/storage/a.png')),
        );
    }

    public function test_external_and_non_storage_values_are_left_alone(): void
    {
        // A third-party host is never rewritten, even with a /storage/ path.
        $this->assertSame('https://cdn.evil.test/storage/a.png', MediaUrl::resolve('https://cdn.evil.test/storage/a.png'));
        $this->assertSame('https://images.example.org/p/1.jpg', MediaUrl::resolve('https://images.example.org/p/1.jpg'));
        $this->assertSame('http://localhost:8000/api/v1/x', MediaUrl::resolve('http://localhost:8000/api/v1/x'));
        $this->assertSame('🥦', MediaUrl::resolve('🥦'));
        $this->assertSame('', MediaUrl::resolve(''));
        $this->assertNull(MediaUrl::resolve(null));
        $this->assertSame('data:image/png;base64,AAAA', MediaUrl::resolve('data:image/png;base64,AAAA'));
    }
}
