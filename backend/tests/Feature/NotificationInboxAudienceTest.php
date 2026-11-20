<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class NotificationInboxAudienceTest extends TestCase
{
    use RefreshDatabase;

    public function test_partner_app_inbox_only_lists_partner_events(): void
    {
        $user = User::factory()->create();
        $offer = $this->notification($user, 'partner.offer_new');
        $this->notification($user, 'order.placed');
        $this->notification($user, 'driver.ride_request');
        Sanctum::actingAs($user, ['*']);

        $this->getJson('/api/v1/notifications?audience=delivery_partner')
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $offer->id);

        $this->getJson('/api/v1/notifications/unread-count?audience=delivery_partner')
            ->assertOk()
            ->assertJsonPath('data.count', 1);

        // Without an audience every notification of the user is listed (customer app behaviour).
        $this->getJson('/api/v1/notifications')->assertOk()->assertJsonCount(3, 'data.data');
    }

    public function test_mark_all_read_with_audience_leaves_other_inboxes_unread(): void
    {
        $user = User::factory()->create();
        $driverEvent = $this->notification($user, 'driver.trip_completed');
        $customerEvent = $this->notification($user, 'ride.completed');
        Sanctum::actingAs($user, ['*']);

        $this->postJson('/api/v1/notifications/read-all?audience=driver')->assertOk();

        $this->assertTrue($driverEvent->fresh()->is_read);
        $this->assertFalse($customerEvent->fresh()->is_read);
    }

    public function test_audience_filter_never_exposes_another_users_notifications(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $this->notification($other, 'partner.offer_new');
        Sanctum::actingAs($user, ['*']);

        $this->getJson('/api/v1/notifications?audience=delivery_partner')->assertOk()->assertJsonCount(0, 'data.data');
        $this->getJson('/api/v1/notifications?audience=unknown')->assertOk()->assertJsonCount(0, 'data.data');
    }

    public function test_referral_and_account_events_reach_partner_driver_and_vendor_inboxes(): void
    {
        $user = User::factory()->create();
        $this->notification($user, 'referral.vendor_completed');
        $this->notification($user, 'account.password_set_by_admin');
        $this->notification($user, 'order.placed');
        Sanctum::actingAs($user, ['*']);

        foreach (['delivery_partner', 'driver', 'vendor'] as $audience) {
            $this->getJson('/api/v1/notifications?audience='.$audience)
                ->assertOk()
                ->assertJsonCount(2, 'data.data');
        }

        // Customer orders still stay out of the partner inbox.
        $this->getJson('/api/v1/notifications?audience=delivery_partner')
            ->assertJsonMissing(['event' => 'order.placed']);
    }

    private function notification(User $user, string $event): Notification
    {
        return Notification::create([
            'user_id' => $user->id,
            'title' => $event,
            'body' => 'Body',
            'type' => 'order',
            'channel' => 'in_app',
            'data' => ['event' => $event],
            'is_read' => false,
            'sent_at' => now(),
        ]);
    }
}
