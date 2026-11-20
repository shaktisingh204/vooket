<?php

namespace Tests\Feature;

use App\Exceptions\ImmutableRecordException;
use App\Exceptions\PaymentMethodNotAllowedException;
use App\Models\AuditLog;
use App\Models\CustomerAccountEvent;
use App\Models\CustomerLevelTier;
use App\Models\IntegrationSetting;
use App\Models\Order;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\VehicleType;
use App\Notifications\ResetPasswordNotification;
use App\Services\CustomerPaymentPermissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminCustomerManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_list_and_detail_show_the_required_columns_without_the_password(): void
    {
        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);
        $customer = $this->makeCustomer(['avatar' => 'https://cdn.example.com/a.png', 'password' => Hash::make('Secret123!')]);

        $list = $this->getJson('/api/v1/admin/users?user_type=customer')->assertOk();
        $row = collect($list->json('data'))->firstWhere('id', $customer->id);

        $this->assertSame($customer->id, $row['customer_id']);
        $this->assertSame('https://cdn.example.com/a.png', $row['profile_photo']);
        $this->assertTrue($row['cod_enabled']);
        $this->assertTrue($row['online_enabled']);
        $this->assertEquals(0, $row['wallet_balance']);
        $this->assertSame('bronze', $row['customer_level']['slug']);
        $this->assertTrue($row['has_password']);
        $this->assertArrayNotHasKey('password', $row);
        $this->assertStringNotContainsString('Secret123', $list->getContent());
        $this->assertStringNotContainsString((string) $customer->password, $list->getContent());

        $detail = $this->getJson("/api/v1/admin/users/{$customer->id}")->assertOk();
        $detail->assertJsonPath('data.customer_level.slug', 'bronze')
            ->assertJsonPath('data.cod_enabled', true)
            ->assertJsonPath('data.online_enabled', true)
            ->assertJsonPath('data.profile_photo', 'https://cdn.example.com/a.png')
            ->assertJsonMissingPath('data.password');
    }

    public function test_uploaded_avatar_path_is_returned_as_a_url_and_detail_lists_level_choices(): void
    {
        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);
        $customer = $this->makeCustomer(['avatar' => 'avatars/me.jpg']);
        $noPhoto = $this->makeCustomer(['avatar' => null]);

        $list = $this->getJson('/api/v1/admin/users?user_type=customer')->assertOk();
        $row = collect($list->json('data'))->firstWhere('id', $customer->id);
        $this->assertStringStartsWith('http', (string) $row['profile_photo']);
        $this->assertStringEndsWith('/storage/avatars/me.jpg', (string) $row['profile_photo']);
        $this->assertNull(collect($list->json('data'))->firstWhere('id', $noPhoto->id)['profile_photo']);

        $detail = $this->getJson("/api/v1/admin/users/{$customer->id}")->assertOk();
        $this->assertSame(
            ['bronze', 'silver', 'gold', 'platinum'],
            collect($detail->json('data.customer_level_options'))->pluck('slug')->all()
        );
        $detail->assertJsonPath('data.customer_level_options.0.name', 'Bronze');
    }

    public function test_a_users_update_admin_without_settings_access_gets_level_choices_from_the_detail(): void
    {
        Sanctum::actingAs($this->makeAdminWithPermissions('support_admin', ['users.view', 'users.update']), ['*']);
        $customer = $this->makeCustomer();

        $this->getJson('/api/v1/admin/settings/customer-levels')->assertForbidden();
        $this->getJson("/api/v1/admin/users/{$customer->id}")
            ->assertOk()
            ->assertJsonCount(4, 'data.customer_level_options');
        $this->putJson("/api/v1/admin/users/{$customer->id}/level", ['level' => 'silver', 'reason' => 'Loyal since launch'])
            ->assertOk()
            ->assertJsonPath('data.slug', 'silver');
    }

    public function test_list_filters_by_cod_status(): void
    {
        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);
        $codOff = $this->makeCustomer();
        $codOff->forceFill(['cod_enabled' => false])->save();
        $codOn = $this->makeCustomer();

        $ids = collect($this->getJson('/api/v1/admin/users?user_type=customer&cod=disabled')->assertOk()->json('data'))->pluck('id');

        $this->assertTrue($ids->contains($codOff->id));
        $this->assertFalse($ids->contains($codOn->id));
    }

    public function test_level_is_computed_from_completed_orders_rides_and_spend(): void
    {
        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);
        $customer = $this->makeCustomer();

        // Silver needs 5 completed and ₹1000 spend (seeded defaults).
        foreach (range(1, 5) as $i) {
            $this->makeOrder($customer, 'DELIVERED', 250);
        }
        // Cancelled orders never count.
        $this->makeOrder($customer, 'CANCELLED', 99999);

        $this->getJson("/api/v1/admin/users/{$customer->id}")
            ->assertOk()
            ->assertJsonPath('data.customer_level.slug', 'silver')
            ->assertJsonPath('data.customer_level.stats.completed_count', 5)
            ->assertJsonPath('data.customer_level.next.slug', 'gold');

        $row = collect($this->getJson('/api/v1/admin/users?user_type=customer')->json('data'))->firstWhere('id', $customer->id);
        $this->assertSame('silver', $row['customer_level']['slug']);
    }

    public function test_changing_payment_permissions_requires_a_reason_and_is_recorded_with_who_why_and_when(): void
    {
        $admin = $this->makeAdminWithPermissions('support_admin', ['users.view', 'users.update']);
        $admin->forceFill(['name' => 'Priya Staff'])->save();
        Sanctum::actingAs($admin, ['*']);
        $customer = $this->makeCustomer();

        $this->putJson("/api/v1/admin/users/{$customer->id}/payment-permissions", ['cod_enabled' => false])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['reason'], 'errors');
        $this->assertTrue($customer->fresh()->codEnabled());

        $this->putJson("/api/v1/admin/users/{$customer->id}/payment-permissions", ['cod_enabled' => false, 'reason' => 'Repeated fake COD orders'])
            ->assertOk()
            ->assertJsonPath('data.cod_enabled', false);

        $this->assertFalse($customer->fresh()->codEnabled());
        $event = CustomerAccountEvent::query()->where('user_id', $customer->id)->sole();
        $this->assertSame(CustomerAccountEvent::EVENT_PAYMENT_PERMISSION_CHANGED, $event->event);
        $this->assertSame('Priya Staff', $event->actor_name);
        $this->assertSame($admin->id, $event->actor_id);
        $this->assertSame('support_admin', $event->actor_role);
        $this->assertSame('Repeated fake COD orders', $event->reason);
        $this->assertSame(['cod_enabled' => true], $event->old_values);
        $this->assertSame(['cod_enabled' => false], $event->new_values);
        $this->assertNotNull($event->created_at);
        $this->assertDatabaseHas('audit_logs', ['action' => 'customer_payment_permissions_changed', 'entity_id' => $customer->id, 'user_id' => $admin->id]);

        // Turning COD back on (Online -> COD) is recorded the same way.
        $this->putJson("/api/v1/admin/users/{$customer->id}/payment-permissions", ['cod_enabled' => true, 'reason' => 'Verified customer by phone'])
            ->assertOk();

        $this->getJson("/api/v1/admin/users/{$customer->id}/history")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.reason', 'Verified customer by phone')
            ->assertJsonPath('data.0.new_values.cod_enabled', true)
            ->assertJsonPath('data.0.actor_name', 'Priya Staff');
    }

    public function test_a_no_op_or_empty_permission_change_is_rejected_and_not_recorded(): void
    {
        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);
        $customer = $this->makeCustomer();

        $this->putJson("/api/v1/admin/users/{$customer->id}/payment-permissions", ['cod_enabled' => true, 'reason' => 'Nothing really'])
            ->assertStatus(422);
        $this->putJson("/api/v1/admin/users/{$customer->id}/payment-permissions", ['reason' => 'Nothing really'])
            ->assertStatus(422);
        $this->putJson("/api/v1/admin/users/{$customer->id}/payment-permissions", ['cod_enabled' => false, 'reason' => 'x'])
            ->assertStatus(422);

        $this->assertSame(0, CustomerAccountEvent::query()->count());
    }

    public function test_view_only_admin_can_read_history_but_cannot_change_a_customer(): void
    {
        Sanctum::actingAs($this->makeAdminWithPermissions('support_admin', ['users.view']), ['*']);
        $customer = $this->makeCustomer();

        $this->getJson("/api/v1/admin/users/{$customer->id}/history")->assertOk();
        $this->putJson("/api/v1/admin/users/{$customer->id}/payment-permissions", ['cod_enabled' => false, 'reason' => 'Trying it out'])->assertForbidden();
        $this->putJson("/api/v1/admin/users/{$customer->id}/level", ['level' => 'gold', 'reason' => 'Trying it out'])->assertForbidden();
        $this->postJson("/api/v1/admin/users/{$customer->id}/temporary-password", ['reason' => 'Trying it out'])->assertForbidden();
        $this->putJson('/api/v1/admin/settings/customer-levels', ['tiers' => []])->assertForbidden();

        $this->assertTrue($customer->fresh()->codEnabled());
    }

    public function test_customer_cannot_reach_admin_customer_endpoints_or_enable_cod_on_themselves(): void
    {
        $customer = $this->makeCustomer();
        $customer->forceFill(['cod_enabled' => false])->save();
        Sanctum::actingAs($customer, ['*']);

        $this->putJson("/api/v1/admin/users/{$customer->id}/payment-permissions", ['cod_enabled' => true, 'reason' => 'Let me pay cash'])->assertForbidden();
        $this->putJson('/api/v1/profile', ['cod_enabled' => true, 'online_enabled' => true])->assertOk();

        $this->assertFalse($customer->fresh()->codEnabled());
    }

    public function test_cod_disabled_customer_cannot_place_a_cash_order_or_book_a_cash_ride(): void
    {
        $customer = $this->makeCustomer();
        $customer->forceFill(['cod_enabled' => false])->save();
        Sanctum::actingAs($customer, ['*']);

        $this->postJson('/api/v1/orders', ['order_type' => 'food', 'payment_method' => 'cash_on_delivery'])
            ->assertStatus(422)
            ->assertJsonPath('errors.reason.0', 'cod_disabled');
        // No method means cash on delivery.
        $this->postJson('/api/v1/orders', ['order_type' => 'food'])
            ->assertStatus(422)
            ->assertJsonPath('errors.reason.0', 'cod_disabled');

        $vehicleType = VehicleType::factory()->create();
        $ride = [
            'pickup_latitude' => 28.55, 'pickup_longitude' => 77.10,
            'destination_latitude' => 28.60, 'destination_longitude' => 77.20,
            'vehicle_type_id' => $vehicleType->id,
        ];
        $this->postJson('/api/v1/rides', $ride + ['payment_method' => 'cash'])
            ->assertStatus(422)
            ->assertJsonPath('errors.reason.0', 'cod_disabled');
        $this->postJson('/api/v1/rides', $ride)
            ->assertStatus(422)
            ->assertJsonPath('errors.reason.0', 'cod_disabled');

        $this->assertSame(0, Order::query()->count());
    }

    public function test_online_disabled_customer_cannot_pay_online_but_wallet_stays_allowed(): void
    {
        $customer = $this->makeCustomer();
        $customer->forceFill(['online_enabled' => false])->save();
        $service = app(CustomerPaymentPermissionService::class);

        try {
            $service->assertAllowed($customer, 'online');
            $this->fail('Online payment should be refused.');
        } catch (PaymentMethodNotAllowedException $e) {
            $this->assertSame('online_payment_disabled', $e->reason);
        }

        $service->assertAllowed($customer, 'wallet');
        $service->assertAllowed($customer, 'cash_on_delivery');
        $this->addToAssertionCount(2);
    }

    public function test_system_change_is_recorded_as_system_and_is_idempotent(): void
    {
        $customer = $this->makeCustomer();
        $service = app(CustomerPaymentPermissionService::class);

        $this->assertTrue($service->disableCodBySystem($customer, 'Cancelled 2 orders', ['order_ids' => [1, 2]]));
        $this->assertFalse($service->disableCodBySystem($customer, 'Cancelled 2 orders'));

        $event = CustomerAccountEvent::query()->where('user_id', $customer->id)->sole();
        $this->assertSame(CustomerAccountEvent::ACTOR_SYSTEM, $event->actor_type);
        $this->assertSame('System', $event->actor_name);
        $this->assertNull($event->actor_id);
        $this->assertSame(['order_ids' => [1, 2]], $event->meta);
        $this->assertFalse($customer->fresh()->codEnabled());
    }

    public function test_history_rows_are_append_only(): void
    {
        $customer = $this->makeCustomer();
        app(CustomerPaymentPermissionService::class)->disableCodBySystem($customer, 'Rule fired');
        $event = CustomerAccountEvent::query()->sole();

        $this->expectException(ImmutableRecordException::class);
        $event->update(['reason' => 'rewritten']);
    }

    public function test_ban_activate_wallet_and_profile_changes_are_recorded_in_history(): void
    {
        $admin = $this->makeSuperAdmin();
        Sanctum::actingAs($admin, ['*']);
        $customer = $this->makeCustomer(['name' => 'Old Name']);

        $this->putJson("/api/v1/admin/users/{$customer->id}/status", ['action' => 'ban', 'ban_reason' => 'Abusive to riders'])->assertOk();
        $this->putJson("/api/v1/admin/users/{$customer->id}/status", ['action' => 'activate', 'reason' => 'Appeal accepted'])->assertOk();

        $key = 'adj-'.Str::random(8);
        $this->postJson("/api/v1/admin/users/{$customer->id}/wallet", ['wallet_type' => 'customer', 'amount' => 150, 'type' => 'credit', 'note' => 'Goodwill credit', 'idempotency_key' => $key])->assertOk();
        // A replay of the same adjustment is not recorded twice.
        $this->postJson("/api/v1/admin/users/{$customer->id}/wallet", ['wallet_type' => 'customer', 'amount' => 150, 'type' => 'credit', 'note' => 'Goodwill credit', 'idempotency_key' => $key])->assertOk();

        $this->putJson("/api/v1/admin/users/{$customer->id}/profile", ['name' => 'New Name'])->assertStatus(422);
        $this->putJson("/api/v1/admin/users/{$customer->id}/profile", ['name' => 'New Name', 'email' => 'x@example.com', 'reason' => 'Customer asked by phone'])->assertStatus(422);
        $this->putJson("/api/v1/admin/users/{$customer->id}/profile", ['name' => 'New Name', 'reason' => 'Customer asked by phone'])->assertOk();

        $events = CustomerAccountEvent::query()->where('user_id', $customer->id)->orderBy('id')->get();
        $this->assertSame([
            CustomerAccountEvent::EVENT_BANNED,
            CustomerAccountEvent::EVENT_ACTIVATED,
            CustomerAccountEvent::EVENT_WALLET_ADJUSTED,
            CustomerAccountEvent::EVENT_PROFILE_UPDATED,
        ], $events->pluck('event')->all());
        $this->assertSame('Abusive to riders', $events[0]->reason);
        $this->assertSame('Appeal accepted', $events[1]->reason);
        $this->assertSame('Goodwill credit', $events[2]->reason);
        $this->assertEquals(150, $events[2]->new_values['amount']);
        $this->assertEquals(150, $events[2]->new_values['balance_after']);
        $this->assertSame(['name' => 'Old Name'], $events[3]->old_values);
        $this->assertSame('New Name', $customer->fresh()->name);
        $this->assertTrue($events->every(fn ($e) => $e->actor_id === $admin->id));

        $this->getJson("/api/v1/admin/users/{$customer->id}")->assertJsonPath('data.wallet_balance', 150);
    }

    public function test_admin_can_override_a_level_with_a_reason(): void
    {
        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);
        $customer = $this->makeCustomer();

        $this->putJson("/api/v1/admin/users/{$customer->id}/level", ['level' => 'gold'])->assertStatus(422);
        $this->putJson("/api/v1/admin/users/{$customer->id}/level", ['level' => 'diamond', 'reason' => 'VIP partner account'])->assertStatus(422);

        $this->putJson("/api/v1/admin/users/{$customer->id}/level", ['level' => 'gold', 'reason' => 'VIP partner account'])
            ->assertOk()
            ->assertJsonPath('data.slug', 'gold')
            ->assertJsonPath('data.is_override', true)
            ->assertJsonPath('data.computed_slug', 'bronze');

        $this->putJson("/api/v1/admin/users/{$customer->id}/level", ['level' => null, 'reason' => 'Back to computed'])
            ->assertOk()
            ->assertJsonPath('data.slug', 'bronze')
            ->assertJsonPath('data.is_override', false);

        $this->assertSame(2, CustomerAccountEvent::query()->where('event', CustomerAccountEvent::EVENT_LEVEL_OVERRIDDEN)->count());
    }

    public function test_level_thresholds_are_admin_configurable_and_validated(): void
    {
        $admin = $this->makeAdminWithPermissions('operations_admin', ['settings.view', 'settings.update']);
        Sanctum::actingAs($admin, ['*']);
        $customer = $this->makeCustomer();
        $customer->forceFill(['customer_level_override' => 'platinum'])->save();

        $this->getJson('/api/v1/admin/settings/customer-levels')->assertOk()->assertJsonCount(4, 'data');

        // Thresholds must not decrease.
        $this->putJson('/api/v1/admin/settings/customer-levels', ['tiers' => [
            ['slug' => 'bronze', 'name' => 'Bronze', 'min_completed' => 10, 'min_spend' => 0],
            ['slug' => 'silver', 'name' => 'Silver', 'min_completed' => 5, 'min_spend' => 100],
        ]])->assertStatus(422);
        // Duplicate keys.
        $this->putJson('/api/v1/admin/settings/customer-levels', ['tiers' => [
            ['slug' => 'bronze', 'name' => 'Bronze', 'min_completed' => 0, 'min_spend' => 0],
            ['slug' => 'bronze', 'name' => 'Again', 'min_completed' => 1, 'min_spend' => 1],
        ]])->assertStatus(422);
        $this->putJson('/api/v1/admin/settings/customer-levels', ['tiers' => [
            ['slug' => 'Bad Slug!', 'name' => 'Bronze', 'min_completed' => 0, 'min_spend' => -1],
        ]])->assertStatus(422);
        $this->assertSame(4, CustomerLevelTier::query()->count());

        $this->putJson('/api/v1/admin/settings/customer-levels', ['tiers' => [
            ['slug' => 'bronze', 'name' => 'Bronze', 'min_completed' => 0, 'min_spend' => 0],
            ['slug' => 'silver', 'name' => 'Silver', 'min_completed' => 1, 'min_spend' => 100],
        ]])->assertOk()->assertJsonCount(2, 'data');

        $this->makeOrder($customer, 'DELIVERED', 120);

        // Platinum was removed, so the dangling pin is cleared and the
        // computed level applies with the new thresholds.
        $this->assertNull($customer->fresh()->customer_level_override);
        $cleared = CustomerAccountEvent::query()->where('user_id', $customer->id)->sole();
        $this->assertSame(CustomerAccountEvent::EVENT_LEVEL_OVERRIDDEN, $cleared->event);
        $this->assertSame(['customer_level_override' => 'platinum'], $cleared->old_values);
        $this->assertSame($admin->id, $cleared->actor_id);
        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);
        $this->getJson("/api/v1/admin/users/{$customer->id}")->assertJsonPath('data.customer_level.slug', 'silver');
        $this->assertDatabaseHas('audit_logs', ['action' => 'customer_level_tiers_updated', 'user_id' => $admin->id]);
    }

    public function test_temporary_password_is_generated_once_revokes_sessions_and_is_audited_without_the_secret(): void
    {
        $admin = $this->makeSuperAdmin();
        Sanctum::actingAs($admin, ['*']);
        $customer = $this->makeCustomer(['password' => null]);
        $customer->createToken('phone');

        $this->postJson("/api/v1/admin/users/{$customer->id}/temporary-password", [])->assertStatus(422);

        $response = $this->postJson("/api/v1/admin/users/{$customer->id}/temporary-password", ['reason' => 'Customer locked out, verified by ID'])
            ->assertOk();
        $temporary = $response->json('data.temporary_password');

        $this->assertIsString($temporary);
        $this->assertGreaterThanOrEqual(12, strlen($temporary));
        $this->assertTrue(Hash::check($temporary, $customer->fresh()->password));
        $this->assertSame(0, $customer->tokens()->count());

        $event = CustomerAccountEvent::query()->where('event', CustomerAccountEvent::EVENT_TEMPORARY_PASSWORD_SET)->sole();
        $this->assertSame($admin->id, $event->actor_id);
        $this->assertStringNotContainsString($temporary, json_encode($event->toArray()));
        $this->assertStringNotContainsString($temporary, json_encode(AuditLog::query()->get()->toArray()));

        // The detail screen never shows it again.
        $this->assertStringNotContainsString($temporary, $this->getJson("/api/v1/admin/users/{$customer->id}")->getContent());
    }

    public function test_credential_actions_are_refused_for_admin_accounts_and_self(): void
    {
        $granular = $this->makeAdminWithPermissions('support_admin', ['users.view', 'users.update']);
        $superAdmin = $this->makeSuperAdmin();
        Sanctum::actingAs($granular, ['*']);

        $this->postJson("/api/v1/admin/users/{$superAdmin->id}/temporary-password", ['reason' => 'Take over attempt'])->assertForbidden();
        $this->postJson("/api/v1/admin/users/{$superAdmin->id}/password-reset", [])->assertForbidden();
        $this->putJson("/api/v1/admin/users/{$superAdmin->id}/profile", ['name' => 'Hacked', 'reason' => 'Take over attempt'])->assertForbidden();
        $this->putJson("/api/v1/admin/users/{$superAdmin->id}/payment-permissions", ['cod_enabled' => false, 'reason' => 'Take over attempt'])->assertForbidden();
        $this->postJson("/api/v1/admin/users/{$granular->id}/temporary-password", ['reason' => 'Myself here'])->assertStatus(422);

        Sanctum::actingAs($superAdmin, ['*']);
        $this->postJson("/api/v1/admin/users/{$granular->id}/temporary-password", ['reason' => 'Use the roles screen'])->assertForbidden();

        $this->assertSame(0, CustomerAccountEvent::query()->count());
    }

    public function test_password_reset_link_is_sent_for_password_accounts_and_recorded(): void
    {
        Notification::fake();
        $this->enableSmtp();
        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);

        $otpOnly = $this->makeCustomer(['password' => null, 'email' => 'otp@example.com']);
        $noEmail = $this->makeCustomer(['password' => Hash::make('Secret123!'), 'email' => null]);
        $customer = $this->makeCustomer(['password' => Hash::make('Secret123!'), 'email' => 'cust@example.com']);

        $this->postJson("/api/v1/admin/users/{$otpOnly->id}/password-reset")->assertStatus(422);
        $banned = $this->makeCustomer(['password' => Hash::make('Secret123!'), 'email' => 'banned@example.com', 'is_active' => false, 'banned_at' => now()]);
        $this->postJson("/api/v1/admin/users/{$banned->id}/password-reset")->assertStatus(422);
        Notification::assertNotSentTo($banned, ResetPasswordNotification::class);
        $this->postJson("/api/v1/admin/users/{$noEmail->id}/password-reset")->assertStatus(422);

        $this->postJson("/api/v1/admin/users/{$customer->id}/password-reset")->assertOk();
        Notification::assertSentTo($customer, ResetPasswordNotification::class);

        $this->assertDatabaseHas('customer_account_events', ['user_id' => $customer->id, 'event' => CustomerAccountEvent::EVENT_PASSWORD_RESET_SENT]);
        $this->assertSame(1, CustomerAccountEvent::query()->count());
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeCustomer(array $attributes = []): User
    {
        $customer = User::factory()->create(array_merge(['user_type' => 'customer', 'is_active' => true], $attributes));
        if (array_key_exists('password', $attributes) && $attributes['password'] === null) {
            $customer->forceFill(['password' => null])->save();
        }

        return $customer->fresh();
    }

    private function makeOrder(User $customer, string $status, float $total): Order
    {
        return Order::query()->forceCreate([
            'order_number' => 'ORD_'.Str::upper(Str::random(10)),
            'user_id' => $customer->id,
            'order_type' => 'food',
            'status' => $status,
            'payment_method' => 'cash_on_delivery',
            'payment_status' => 'PAID',
            'subtotal' => $total,
            'total_amount' => $total,
        ]);
    }

    private function enableSmtp(): void
    {
        config(['integrations.mode' => 'test']);
        IntegrationSetting::query()->updateOrCreate(['service' => 'smtp'], [
            'provider' => 'smtp',
            'environment' => 'test',
            'is_enabled' => true,
            'credentials' => [
                'host' => 'smtp.example.com',
                'port' => '587',
                'encryption' => 'tls',
                'username' => 'mailer@example.com',
                'password' => 'super-secret-password',
                'from_email' => 'no-reply@example.com',
                'from_name' => 'Super App',
            ],
        ]);
        Cache::flush();
    }

    private function makeSuperAdmin(): User
    {
        $role = Role::updateOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin', 'is_system' => true]);
        $admin = User::factory()->create(['user_type' => 'super_admin', 'is_active' => true]);
        $admin->roles()->sync([$role->id]);

        return $admin;
    }

    /**
     * @param  list<string>  $slugs
     */
    private function makeAdminWithPermissions(string $roleSlug, array $slugs): User
    {
        $role = Role::updateOrCreate(['slug' => $roleSlug], ['name' => ucwords(str_replace('_', ' ', $roleSlug)), 'is_system' => true]);
        $permissionIds = collect($slugs)->map(fn (string $slug) => Permission::firstOrCreate(
            ['slug' => $slug],
            ['name' => $slug, 'module' => explode('.', $slug)[0]],
        )->id);
        $role->permissions()->sync($permissionIds);

        $admin = User::factory()->create(['user_type' => 'admin', 'is_active' => true]);
        $admin->roles()->sync([$role->id]);

        return $admin;
    }
}
