<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminTaxRuleTypeTest extends TestCase
{
    use RefreshDatabase;

    public function test_fixed_tax_rules_are_refused_because_pricing_never_applies_them(): void
    {
        $role = Role::updateOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin', 'is_system' => true]);
        $admin = User::factory()->create(['user_type' => 'super_admin', 'is_active' => true]);
        $admin->roles()->sync([$role->id]);
        Sanctum::actingAs($admin, ['*']);

        $this->postJson('/api/v1/admin/tax-rules', ['name' => 'Cess', 'service' => 'grocery', 'type' => 'fixed', 'rate' => 2])
            ->assertStatus(422);

        $this->postJson('/api/v1/admin/tax-rules', ['name' => 'GST', 'service' => 'grocery', 'type' => 'percentage', 'rate' => 5])
            ->assertCreated();
    }
}
