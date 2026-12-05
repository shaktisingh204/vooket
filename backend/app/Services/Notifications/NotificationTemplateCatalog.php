<?php

namespace App\Services\Notifications;

use App\Models\NotificationTemplate;

/**
 * Default copy for every transactional notification (proposal §7.2).
 *
 * An admin can override any entry by creating a NotificationTemplate row with
 * the same key (title_template/body_template/sms_template); setting that row
 * inactive switches the notification off. Placeholders use {name} or
 * {{name}} syntax.
 */
class NotificationTemplateCatalog
{
    /**
     * sms_flow names the otp integration credential holding the MSG91 flow id
     * the SMS is sent through.
     *
     * @var array<string,array{name:string,type:string,title:string,body:string,sms?:string,sms_flow?:string}>
     */
    public const DEFAULTS = [
        // Customer — orders
        'order.placed' => ['name' => 'Order placed', 'type' => 'order', 'title' => 'Order placed', 'body' => 'Your order #{order_number} has been placed. We will let you know once {vendor_name} accepts it.'],
        'order.accepted' => ['name' => 'Order accepted', 'type' => 'order', 'title' => 'Order accepted', 'body' => '{vendor_name} accepted your order #{order_number}.'],
        'order.prepared' => ['name' => 'Order being prepared', 'type' => 'order', 'title' => 'Order being prepared', 'body' => '{vendor_name} is preparing your order #{order_number}.'],
        'order.ready' => ['name' => 'Order ready', 'type' => 'order', 'title' => 'Order ready', 'body' => 'Your order #{order_number} is ready and waiting for pickup.'],
        'order.partner_assigned' => ['name' => 'Delivery partner assigned', 'type' => 'order', 'title' => 'Delivery partner assigned', 'body' => '{partner_name} will deliver your order #{order_number}.'],
        'order.picked' => ['name' => 'Out for delivery', 'type' => 'order', 'title' => 'Out for delivery', 'body' => 'Your order #{order_number} has been picked up and is on its way.'],
        'order.arrived' => ['name' => 'Partner arrived', 'type' => 'order', 'title' => 'Your order has arrived', 'body' => 'The delivery partner has arrived with order #{order_number}.'],
        'order.delivered' => ['name' => 'Order delivered', 'type' => 'order', 'title' => 'Order delivered', 'body' => 'Your order #{order_number} has been delivered. Enjoy!'],
        'order.cancelled' => ['name' => 'Order cancelled', 'type' => 'order', 'title' => 'Order cancelled', 'body' => 'Your order #{order_number} has been cancelled.'],
        'order.delivery_otp' => ['name' => 'Delivery OTP', 'type' => 'order', 'title' => 'Delivery OTP', 'body' => 'Share the delivery OTP with your delivery partner for order #{order_number}.', 'sms' => 'Your delivery OTP for order #{order_number} is {otp}. Share it only with your delivery partner.', 'sms_flow' => 'delivery_otp_flow_id'],

        // Customer — account
        'customer.cod_disabled' => ['name' => 'Customer: cash on delivery disabled', 'type' => 'system', 'title' => 'Cash on delivery turned off', 'body' => 'Cash on delivery has been disabled on your account after {count} cancellations. Please pay online or with your wallet.'],

        // Customer — food
        'restaurant.opened' => ['name' => 'Restaurant open again', 'type' => 'system', 'title' => '{restaurant_name} is open now', 'body' => '{restaurant_name} is taking orders again. Order now before it gets busy.'],

        // Customer — rides
        'ride.accepted' => ['name' => 'Ride accepted', 'type' => 'ride', 'title' => 'Driver on the way', 'body' => '{driver_name} accepted your ride{vehicle_suffix}.'],
        'ride.driver_arriving' => ['name' => 'Driver arriving', 'type' => 'ride', 'title' => 'Driver arriving', 'body' => '{driver_name} is arriving at your pickup point.'],
        'ride.driver_arrived' => ['name' => 'Driver arrived', 'type' => 'ride', 'title' => 'Driver has arrived', 'body' => '{driver_name} is waiting at your pickup point.'],
        'ride.started' => ['name' => 'Ride started', 'type' => 'ride', 'title' => 'Ride started', 'body' => 'Your ride to {destination} has started. Have a safe trip!'],
        'ride.completed' => ['name' => 'Ride completed', 'type' => 'ride', 'title' => 'Ride completed', 'body' => 'You have reached {destination}. Fare: ₹{fare}.'],
        'ride.cancelled' => ['name' => 'Ride cancelled', 'type' => 'ride', 'title' => 'Ride cancelled', 'body' => 'Your ride #{ride_number} has been cancelled.'],
        'ride.no_driver' => ['name' => 'No driver found', 'type' => 'ride', 'title' => 'No driver available', 'body' => 'We could not find a driver for your ride. Please try again.'],

        // Vendor
        'vendor.order_new' => ['name' => 'Vendor: new order', 'type' => 'order', 'title' => 'New order #{order_number}', 'body' => 'You have a new order worth ₹{amount}. Accept it now.'],
        'vendor.order_cancelled' => ['name' => 'Vendor: order cancelled', 'type' => 'order', 'title' => 'Order cancelled', 'body' => 'Order #{order_number} has been cancelled.'],
        'vendor.order_status' => ['name' => 'Vendor: order status', 'type' => 'order', 'title' => 'Order #{order_number} update', 'body' => 'Order #{order_number} is now {status_label}.'],
        'vendor.penalty_applied' => ['name' => 'Vendor: penalty charged', 'type' => 'penalty', 'title' => 'Penalty of ₹{amount} charged', 'body' => '{reason_label}{order_suffix}: a penalty of ₹{amount} will be deducted from your next settlement.'],
        'vendor.penalty_warning' => ['name' => 'Vendor: free penalty warning', 'type' => 'penalty', 'title' => 'Penalty warning', 'body' => '{reason_label}{order_suffix}: no charge this time, it was within your free limit for the month. Further cases will be charged.'],
        'vendor.penalty_waived' => ['name' => 'Vendor: penalty waived', 'type' => 'penalty', 'title' => 'Penalty waived', 'body' => 'Your penalty of ₹{amount}{order_suffix} has been waived. {waived_reason}'],
        'vendor.change_request_approved' => ['name' => 'Vendor: change approved', 'type' => 'system', 'title' => 'Your {change_label} change is approved', 'body' => 'An admin approved the new {change_label}. It is now in use.'],
        'vendor.approved' => ['name' => 'Vendor: store approved', 'type' => 'system', 'title' => '{business_name} is approved', 'body' => 'Welcome to Vooket. Open the vendor app to choose your listing fee — prepay or pay in EMI from orders — and start taking orders.'],
        'vendor.rejected' => ['name' => 'Vendor: store rejected', 'type' => 'system', 'title' => '{business_name} application was not approved', 'body' => 'An admin rejected your store. {reason}'],
        'vendor.reactivated' => ['name' => 'Vendor: store reactivated', 'type' => 'system', 'title' => '{business_name} is active again', 'body' => 'Your store has been reactivated. Open the vendor app to resume taking orders.'],
        'vendor.suspended' => ['name' => 'Vendor: store suspended', 'type' => 'system', 'title' => '{business_name} has been suspended', 'body' => 'An admin suspended your store: {reason}. New orders are paused until this is resolved.'],
        'vendor.zone_service_paused' => ['name' => 'Vendor: zone service paused', 'type' => 'system', 'title' => '{service_label} paused in {zone_name}', 'body' => 'Vooket has paused {service_name} in your zone: {reason}. {reopens_text} You will not get new orders until then.'],
        'vendor.zone_service_resumed' => ['name' => 'Vendor: zone service resumed', 'type' => 'system', 'title' => '{service_label} back on in {zone_name}', 'body' => '{service_label} in your zone have reopened. You can take new orders again.'],
        'vendor.change_request_rejected' => ['name' => 'Vendor: change rejected', 'type' => 'system', 'title' => 'Your {change_label} change was not approved', 'body' => 'An admin rejected the new {change_label}. Your current details stay in use. {reason}'],

        // Admin staff
        'staff.task_assigned' => ['name' => 'Staff: task assigned', 'type' => 'system', 'title' => 'New task {task_number}', 'body' => '{title}{due_suffix}. Open My tasks in the admin panel to start it.'],

        // Restaurant referrals (any referrer: vendor, delivery partner, rider)
        'referral.vendor_approved' => ['name' => 'Referral: restaurant approved', 'type' => 'wallet', 'title' => '{restaurant_name} is now live', 'body' => 'The restaurant you referred was approved. You earn ₹{amount} once it delivers {required_orders} orders within {window_days} days.'],
        'referral.vendor_completed' => ['name' => 'Referral: incentive credited', 'type' => 'wallet', 'title' => 'Referral reward ₹{amount} credited', 'body' => '₹{amount} has been credited to your wallet for referring {restaurant_name}.'],
        'referral.vendor_rejected' => ['name' => 'Referral: rejected', 'type' => 'wallet', 'title' => 'Referral not approved', 'body' => 'Your referral of {restaurant_name} was not approved. {reason}'],

        // Partner / rider referrals (a partner or rider refers a new one)
        'referral.fleet_approved' => ['name' => 'Partner referral: approved', 'type' => 'wallet', 'title' => '{partner_name} is now approved', 'body' => 'The partner you referred was approved. You earn ₹{amount} once they complete {required_jobs} {jobs_label} within {window_days} days.'],
        'referral.fleet_completed' => ['name' => 'Partner referral: incentive credited', 'type' => 'wallet', 'title' => 'Referral reward ₹{amount} credited', 'body' => '₹{amount} has been credited to your wallet for referring {partner_name}.'],
        'referral.fleet_rejected' => ['name' => 'Partner referral: rejected', 'type' => 'wallet', 'title' => 'Referral not approved', 'body' => 'Your referral of {partner_name} was not approved. {reason}'],

        // Customer Refer & Earn
        'referral.customer_joined' => ['name' => 'Refer & Earn: friend joined', 'type' => 'wallet', 'title' => '{friend_name} joined with your code', 'body' => 'You earn ₹{amount} in your Vooket wallet when {friend_name} completes their first order.'],
        'referral.customer_reward_referrer' => ['name' => 'Refer & Earn: reward credited (referrer)', 'type' => 'wallet', 'title' => 'You earned ₹{amount}', 'body' => '{friend_name} completed their first order. ₹{amount} has been added to your Vooket wallet.'],
        'referral.customer_reward_referee' => ['name' => 'Refer & Earn: welcome reward credited', 'type' => 'wallet', 'title' => 'Welcome reward ₹{amount} credited', 'body' => '₹{amount} has been added to your Vooket wallet for joining with a referral code.'],

        // Delivery partner
        'partner.offer_new' => ['name' => 'Partner: new delivery request', 'type' => 'order', 'title' => 'New delivery request', 'body' => 'New delivery request for order #{order_number}{distance_suffix}. Accept before it expires.'],
        'partner.delivery_assigned' => ['name' => 'Partner: delivery assigned', 'type' => 'order', 'title' => 'Delivery assigned', 'body' => 'Order #{order_number} is assigned to you. Pick it up from {vendor_name}.'],
        'partner.pickup_ready' => ['name' => 'Partner: pickup reminder', 'type' => 'order', 'title' => 'Order ready for pickup', 'body' => 'Order #{order_number} is ready at {vendor_name}. Please pick it up.'],
        'partner.delivery_completed' => ['name' => 'Partner: delivery completed', 'type' => 'order', 'title' => 'Delivery completed', 'body' => 'Order #{order_number} delivered. Great job!'],
        'partner.delivery_cancelled' => ['name' => 'Partner: delivery cancelled', 'type' => 'order', 'title' => 'Delivery cancelled', 'body' => 'Order #{order_number} has been cancelled. No pickup needed.'],
        'partner.delivery_unassigned' => ['name' => 'Partner: delivery unassigned', 'type' => 'order', 'title' => 'Delivery reassigned', 'body' => 'Order #{order_number} is no longer assigned to you. No pickup needed.'],

        'partner.penalty_applied' => ['name' => 'Partner: penalty charged', 'type' => 'penalty', 'title' => 'Penalty of ₹{amount} charged', 'body' => '{reason_label}{job_suffix}: ₹{amount} will be deducted from your earnings. Contact support if you think this is wrong.'],
        'partner.penalty_waived' => ['name' => 'Partner: penalty waived', 'type' => 'penalty', 'title' => 'Penalty waived', 'body' => 'Your penalty of ₹{amount}{job_suffix} has been waived. {waived_reason}'],

        'partner.zone_service_paused' => ['name' => 'Partner: zone service paused', 'type' => 'system', 'title' => '{service_label} paused in {zone_name}', 'body' => 'Vooket has paused {service_name} in your zone: {reason}. {reopens_text} You will not get new jobs here until then.'],
        'partner.zone_service_resumed' => ['name' => 'Partner: zone service resumed', 'type' => 'system', 'title' => '{service_label} back on in {zone_name}', 'body' => '{service_label} in your zone have reopened. New jobs can come in again.'],

        // Driver
        'driver.ride_request' => ['name' => 'Driver: new ride request', 'type' => 'ride', 'title' => 'New ride request', 'body' => 'Pickup at {pickup}{distance_suffix}. Accept before it expires.'],
        'driver.customer_pickup' => ['name' => 'Driver: customer pickup', 'type' => 'ride', 'title' => 'Pick up your rider', 'body' => 'Head to {pickup} to pick up {customer_name}.'],
        'driver.trip_started' => ['name' => 'Driver: trip started', 'type' => 'ride', 'title' => 'Trip started', 'body' => 'Trip #{ride_number} started. Drop at {destination}.'],
        'driver.trip_completed' => ['name' => 'Driver: trip completed', 'type' => 'ride', 'title' => 'Trip completed', 'body' => 'Trip #{ride_number} completed. Fare: ₹{fare}.'],
        'driver.zone_service_paused' => ['name' => 'Driver: zone service paused', 'type' => 'system', 'title' => '{service_label} paused in {zone_name}', 'body' => 'Vooket has paused {service_name} in your zone: {reason}. {reopens_text} You will not get new ride requests here until then.'],
        'driver.zone_service_resumed' => ['name' => 'Driver: zone service resumed', 'type' => 'system', 'title' => '{service_label} back on in {zone_name}', 'body' => '{service_label} in your zone have reopened. New ride requests can come in again.'],
        'driver.penalty_applied' => ['name' => 'Driver: penalty charged', 'type' => 'penalty', 'title' => 'Penalty of ₹{amount} charged', 'body' => '{reason_label}{job_suffix}: ₹{amount} will be deducted from your earnings. Contact support if you think this is wrong.'],
        'driver.penalty_waived' => ['name' => 'Driver: penalty waived', 'type' => 'penalty', 'title' => 'Penalty waived', 'body' => 'Your penalty of ₹{amount}{job_suffix} has been waived. {waived_reason}'],
        'driver.trip_cancelled' => ['name' => 'Driver: trip cancelled', 'type' => 'ride', 'title' => 'Trip cancelled', 'body' => 'Trip #{ride_number} has been cancelled.'],

        // Account security
        'account.password_set_by_admin' => ['name' => 'Account: password set by admin', 'type' => 'system', 'title' => 'Your password was changed', 'body' => 'Our support team set a temporary password on your account. Sign in with it and change it. If you did not ask for this, contact support.'],

        // Admin
        'admin.sos' => ['name' => 'Admin: SOS raised', 'type' => 'system', 'title' => 'SOS alert on ride #{ride_number}', 'body' => '{reporter} raised an SOS. {message}'],
        'admin.vendor_registered' => ['name' => 'Admin: new vendor registered', 'type' => 'system', 'title' => 'New {vendor_type} pending review', 'body' => '{business_name} submitted documents{zone_suffix}. Review and approve to go live.'],
        'admin.vendor_reapplied' => ['name' => 'Admin: vendor resubmitted', 'type' => 'system', 'title' => '{business_name} resubmitted', 'body' => 'A rejected {vendor_type} vendor reapplied. Reopen their file to review.'],
    ];

    /**
     * Legacy notification keys mapped to their current canonical key. When
     * `resolve()` is called with a legacy key — for example a job queued
     * before a rename deploys — the template of the canonical key is used so
     * no push is dropped.
     *
     * @return array<string,string>
     */
    public static function aliases(): array
    {
        return [
            'order.preparing' => 'order.prepared',
            'order.out_for_delivery' => 'order.picked',
        ];
    }

    /**
     * Canonical list of notification keys the admin can target (voice-prompt
     * uploader dropdown, template editor, etc.).
     *
     * @return list<string>
     */
    public static function keys(): array
    {
        return array_keys(self::DEFAULTS);
    }

    /**
     * @return array{type:string,title:string,body:string,sms:?string,sms_flow:?string}|null null when disabled/unknown
     */
    public function resolve(string $key): ?array
    {
        $canonical = self::aliases()[$key] ?? $key;

        $row = null;
        try {
            $row = NotificationTemplate::query()->where('key', $canonical)->first();
        } catch (\Throwable) {
            $row = null;
        }

        if ($row && ! $row->is_active) {
            return null;
        }

        $default = self::DEFAULTS[$canonical] ?? null;
        if (! $row && ! $default) {
            return null;
        }

        return [
            'type' => (string) ($default['type'] ?? $row?->type ?? 'general'),
            'title' => (string) ($row?->title_template ?: ($default['title'] ?? $canonical)),
            'body' => (string) ($row?->body_template ?: ($default['body'] ?? '')),
            'sms' => $row?->sms_template ?: ($default['sms'] ?? null),
            'sms_flow' => $default['sms_flow'] ?? null,
        ];
    }

    public static function render(string $template, array $vars): string
    {
        $out = preg_replace_callback('/\{\{\s*(\w+)\s*\}\}|\{(\w+)\}/', function ($m) use ($vars) {
            $name = $m[1] !== '' ? $m[1] : $m[2];

            return array_key_exists($name, $vars) && (is_scalar($vars[$name]) || $vars[$name] === null)
                ? (string) $vars[$name]
                : '';
        }, $template);

        return trim(preg_replace('/\s{2,}/', ' ', (string) $out));
    }
}
