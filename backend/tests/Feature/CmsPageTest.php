<?php

namespace Tests\Feature;

use App\Models\CmsPage;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CmsPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_cms_endpoint_returns_active_page_and_404s_otherwise(): void
    {
        CmsPage::create(['slug' => 'terms', 'title' => 'Terms', 'content' => 'Be nice.', 'type' => 'policy']);
        CmsPage::create(['slug' => 'privacy', 'title' => 'Privacy', 'content' => 'Hidden', 'is_active' => false]);

        $this->getJson('/api/v1/cms/terms')
            ->assertOk()
            ->assertJsonPath('data.slug', 'terms')
            ->assertJsonPath('data.content', 'Be nice.');

        $this->getJson('/api/v1/cms/privacy')->assertNotFound();
        $this->getJson('/api/v1/cms/missing')->assertNotFound();
    }

    public function test_admin_can_publish_a_cms_page_and_customers_cannot(): void
    {
        $customer = User::factory()->create(['user_type' => 'customer', 'is_active' => true]);
        Sanctum::actingAs($customer, ['*']);
        $this->putJson('/api/v1/admin/cms-pages/terms', ['title' => 'T', 'content' => 'C'])->assertForbidden();

        $role = Role::updateOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin', 'is_system' => true]);
        $admin = User::factory()->create(['user_type' => 'super_admin', 'is_active' => true]);
        $admin->roles()->sync([$role->id]);
        Sanctum::actingAs($admin, ['*']);

        $this->putJson('/api/v1/admin/cms-pages/terms', ['title' => 'Terms', 'content' => 'Updated terms'])
            ->assertOk();

        $this->getJson('/api/v1/cms/terms')->assertOk()->assertJsonPath('data.content', 'Updated terms');
    }
}
