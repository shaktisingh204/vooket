<?php

namespace App\Http\Controllers\API;

use App\Models\Notification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

class NotificationController extends BaseController
{
    /**
     * Optional `audience` filter: an app that serves one role (the partner /
     * driver app) shows only the events addressed to that role, so a person
     * who also orders as a customer does not see those in the partner inbox.
     *
     * @var array<string, list<string>>
     */
    public const AUDIENCE_EVENT_PREFIXES = [
        // Referral rewards and admin account actions concern the person in
        // every app they use, so they are listed in each role's inbox.
        'delivery_partner' => ['partner.', 'referral.', 'account.'],
        'driver' => ['driver.', 'referral.', 'account.'],
        'vendor' => ['vendor.', 'referral.', 'account.'],
        'customer' => ['order.', 'ride.', 'referral.customer_'],
    ];

    /**
     * The signed-in user's notifications, narrowed to an audience when asked.
     * An unknown audience is ignored rather than leaking or hiding rows.
     */
    private function inbox(Request $request): Builder
    {
        $query = Notification::where('user_id', $request->user()->id);
        $prefixes = self::AUDIENCE_EVENT_PREFIXES[(string) $request->query('audience')] ?? null;

        if ($prefixes !== null) {
            $query->where(function (Builder $query) use ($prefixes): void {
                foreach ($prefixes as $prefix) {
                    $query->orWhere('data->event', 'like', $prefix.'%');
                }
            });
        }

        return $query;
    }

    public function index(Request $request)
    {
        $notifications = $this->inbox($request)
            ->latest()
            ->orderByDesc('id')
            ->paginate($request->get('per_page', 20));

        return $this->success($notifications);
    }

    public function unreadCount(Request $request)
    {
        $count = $this->inbox($request)
            ->where('is_read', false)
            ->count();

        return $this->success(['count' => $count]);
    }

    public function markRead(Request $request, $id)
    {
        $notification = Notification::where('user_id', $request->user()->id)->find($id);

        if (! $notification) {
            return $this->error('Notification not found', null, 404);
        }

        $notification->update(['is_read' => true, 'read_at' => now()]);

        return $this->success($notification->fresh(), 'Notification marked as read');
    }

    public function markAllRead(Request $request)
    {
        $this->inbox($request)
            ->where('is_read', false)
            ->update(['is_read' => true, 'read_at' => now()]);

        return $this->success(null, 'All notifications marked as read');
    }
}
