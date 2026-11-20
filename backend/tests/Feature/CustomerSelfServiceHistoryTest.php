<?php

namespace Tests\Feature;

use App\Models\CustomerAccountEvent;
use App\Models\OtpCode;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Doc2 §4: every change to a customer account is in the admin "History" tab,
 * including changes the customer makes in the app and role changes.
 */
class CustomerSelfServiceHistoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_profile_edits_in_the_app_are_recorded_as_made_by_the_customer(): void
    {
        $customer = $this->customer(['name' => 'Asha Rao', 'language' => 'en']);
        Sanctum::actingAs($customer);

        $this->putJson('/api/v1/profile', ['name' => 'Asha R', 'language' => 'hi', 'notification_preferences' => ['offers' => false]])->assertOk();

        $event = CustomerAccountEvent::where('user_id', $customer->id)->sole();
        $this->assertSame(CustomerAccountEvent::EVENT_PROFILE_UPDATED, $event->event);
        $this->assertSame(CustomerAccountEvent::ACTOR_CUSTOMER, $event->actor_type);
        $this->assertSame($customer->id, $event->actor_id);
        $this->assertSame(['name' => 'Asha Rao', 'language' => 'en'], $event->old_values);
        $this->assertSame(['name' => 'Asha R', 'language' => 'hi'], $event->new_values);
        $this->assertSame(['notification_preferences'], $event->meta['preferences_changed']);

        // The admin History tab shows it.
        Sanctum::actingAs($this->superAdmin());
        $this->getJson("/api/v1/admin/users/{$customer->id}/history")
            ->assertOk()
            ->assertJsonPath('data.0.event', 'profile_updated')
            ->assertJsonPath('data.0.actor_type', 'customer');
    }

    public function test_saving_an_unchanged_profile_records_nothing(): void
    {
        $customer = $this->customer(['name' => 'Same Name']);
        Sanctum::actingAs($customer);

        $this->putJson('/api/v1/profile', ['name' => 'Same Name'])->assertOk();
        $this->putJson('/api/v1/profile', ['currency' => 'USD'])->assertStatus(422);

        $this->assertSame(0, CustomerAccountEvent::where('user_id', $customer->id)->count());
    }

    public function test_phone_email_and_photo_changes_are_recorded_with_masked_values(): void
    {
        Storage::fake('public');
        $customer = $this->customer(['phone' => '9876500011', 'email' => 'old@example.com']);
        Sanctum::actingAs($customer);

        OtpCode::create([
            'phone' => '9123400022', 'destination' => '+919123400022', 'otp' => bcrypt('123456'),
            'purpose' => 'verify', 'token' => 'tok', 'attempts' => 0, 'expires_at' => now()->addMinutes(10),
        ]);
        $this->postJson('/api/v1/profile/phone', ['phone' => '9123400022', 'country_code' => '+91', 'otp' => '123456', 'token' => 'tok'])->assertOk();

        $phone = CustomerAccountEvent::where('user_id', $customer->id)->where('event', 'phone_changed')->sole();
        $this->assertSame(['phone' => '+91 98xxxxxx11'], $phone->old_values);
        $this->assertSame(['phone' => '+91 91xxxxxx22'], $phone->new_values);

        // A wrong OTP changes nothing and records nothing.
        $this->postJson('/api/v1/profile/phone', ['phone' => '9000000099', 'otp' => '000000', 'token' => 'nope'])->assertStatus(422);
        $this->assertSame(1, CustomerAccountEvent::where('user_id', $customer->id)->where('event', 'phone_changed')->count());

        $customer->forceFill([
            'pending_email' => 'new@example.com',
            'pending_email_code' => Hash::make('654321'),
            'pending_email_expires_at' => now()->addMinutes(10),
        ])->save();
        $this->postJson('/api/v1/profile/email/verify', ['code' => '654321'])->assertOk();

        $email = CustomerAccountEvent::where('user_id', $customer->id)->where('event', 'email_changed')->sole();
        $this->assertSame(['email' => 'o***@example.com'], $email->old_values);
        $this->assertSame(['email' => 'n***@example.com'], $email->new_values);

        $this->post('/api/v1/profile/avatar', ['avatar' => UploadedFile::fake()->image('me.png')], ['Accept' => 'application/json'])->assertOk();
        $this->assertTrue(CustomerAccountEvent::where('user_id', $customer->id)->where('event', 'avatar_changed')->exists());
    }

    public function test_account_deletion_is_recorded_without_personal_data(): void
    {
        $customer = $this->customer(['name' => 'Private Person', 'phone' => '9876511122', 'email' => 'private@example.com']);
        Sanctum::actingAs($customer);

        $this->deleteJson('/api/v1/profile', ['reason' => 'Moving abroad'])->assertOk();

        $event = CustomerAccountEvent::where('user_id', $customer->id)->where('event', 'account_deleted')->sole();
        $this->assertSame(CustomerAccountEvent::ACTOR_CUSTOMER, $event->actor_type);
        $this->assertStringContainsString('Moving abroad', $event->reason);
        $row = json_encode($event->toArray());
        $this->assertStringNotContainsString('Private Person', $row);
        $this->assertStringNotContainsString('9876511122', $row);
        $this->assertStringNotContainsString('private@example.com', $row);
    }

    public function test_role_changes_by_an_admin_appear_in_the_customer_history(): void
    {
        $customer = $this->customer();
        $role = Role::firstOrCreate(['slug' => 'support_agent'], ['name' => 'Support Agent']);
        $admin = $this->superAdmin();
        Sanctum::actingAs($admin);

        $this->postJson("/api/v1/admin/users/{$customer->id}/roles", ['role' => $role->id])->assertOk();
        // Assigning a role the user already has is not a change.
        $this->postJson("/api/v1/admin/users/{$customer->id}/roles", ['role' => $role->id])->assertOk();
        $this->deleteJson("/api/v1/admin/users/{$customer->id}/roles/{$role->id}")->assertOk();
        // Removing a role the user does not have is not a change either.
        $this->deleteJson("/api/v1/admin/users/{$customer->id}/roles/{$role->id}")->assertOk();

        $events = CustomerAccountEvent::where('user_id', $customer->id)->orderBy('id')->get();
        $this->assertSame(['role_assigned', 'role_removed'], $events->pluck('event')->all());
        $this->assertSame(['role' => 'support_agent'], $events[0]->new_values);
        $this->assertSame(['role' => 'support_agent'], $events[1]->old_values);
        $this->assertSame($admin->id, $events[0]->actor_id);
        $this->assertSame(CustomerAccountEvent::ACTOR_ADMIN, $events[0]->actor_type);
    }

    public function test_only_a_super_admin_can_change_roles_and_a_refusal_records_nothing(): void
    {
        $customer = $this->customer();
        $role = Role::firstOrCreate(['slug' => 'support_agent'], ['name' => 'Support Agent']);
        Sanctum::actingAs($this->customer());

        $this->postJson("/api/v1/admin/users/{$customer->id}/roles", ['role' => $role->id])->assertForbidden();
        $this->assertSame(0, CustomerAccountEvent::where('user_id', $customer->id)->count());
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function customer(array $attributes = []): User
    {
        $customer = User::factory()->create(array_merge(['user_type' => 'customer', 'is_active' => true], $attributes));
        $customer->roles()->syncWithoutDetaching([Role::firstOrCreate(['slug' => 'customer'], ['name' => 'Customer'])->id]);

        return $customer->fresh();
    }

    private function superAdmin(): User
    {
        $role = Role::updateOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin', 'is_system' => true]);
        $admin = User::factory()->create(['user_type' => 'super_admin', 'is_active' => true]);
        $admin->roles()->sync([$role->id]);

        return $admin;
    }
}
