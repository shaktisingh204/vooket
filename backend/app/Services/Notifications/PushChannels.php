<?php

namespace App\Services\Notifications;

/**
 * Picks the Android notification channel and sound for a push from the app
 * the device token belongs to (push_tokens.app_id) and the notification
 * event. The channel ids must match the channels each Expo app creates:
 *
 *   customer-app-optimized  'default'
 *   vendor-app              'new-orders' (MAX, new_order.wav) + 'default'
 *   delivery-app            'offers' (MAX, offer.wav) + 'default'
 *
 * The choice travels to the senders as reserved data keys (see extract()),
 * because NotificationProviderInterface::sendPush has no options argument.
 */
final class PushChannels
{
    public const DEFAULT_CHANNEL = 'default';

    public const DEFAULT_SOUND = 'default';

    public const DATA_CHANNEL_KEY = '_android_channel_id';

    public const DATA_SOUND_KEY = '_sound';

    /**
     * app_id => [channel, sound, events routed to that channel].
     *
     * @var array<string, array{channel:string, sound:string, events:list<string>}>
     */
    private const URGENT = [
        'partner_app' => [
            'channel' => 'offers',
            'sound' => 'offer.wav',
            'events' => ['partner.offer_new', 'partner.delivery_assigned', 'driver.ride_request'],
        ],
        'driver_app' => [
            'channel' => 'offers',
            'sound' => 'offer.wav',
            'events' => ['driver.ride_request', 'partner.offer_new', 'partner.delivery_assigned'],
        ],
        'vendor_app' => [
            'channel' => 'new-orders',
            'sound' => 'new_order.wav',
            'events' => ['vendor.order_new'],
        ],
    ];

    /**
     * @return array{channel:string, sound:string}
     */
    public static function for(?string $appId, ?string $event): array
    {
        $rule = self::URGENT[(string) $appId] ?? null;

        if ($rule && $event !== null && in_array($event, $rule['events'], true)) {
            return ['channel' => $rule['channel'], 'sound' => $rule['sound']];
        }

        return ['channel' => self::DEFAULT_CHANNEL, 'sound' => self::DEFAULT_SOUND];
    }

    /**
     * Add the routing keys to a push data payload.
     */
    public static function tag(array $data, string $channel, string $sound): array
    {
        $data[self::DATA_CHANNEL_KEY] = $channel;
        $data[self::DATA_SOUND_KEY] = $sound;

        return $data;
    }

    /**
     * Remove the routing keys from a push data payload and return them.
     *
     * @return array{0: array, 1: string, 2: string} [data, channel, sound]
     */
    public static function extract(array $data): array
    {
        $channel = is_string($data[self::DATA_CHANNEL_KEY] ?? null) && $data[self::DATA_CHANNEL_KEY] !== ''
            ? $data[self::DATA_CHANNEL_KEY]
            : self::DEFAULT_CHANNEL;
        $sound = is_string($data[self::DATA_SOUND_KEY] ?? null) && $data[self::DATA_SOUND_KEY] !== ''
            ? $data[self::DATA_SOUND_KEY]
            : self::DEFAULT_SOUND;

        unset($data[self::DATA_CHANNEL_KEY], $data[self::DATA_SOUND_KEY]);

        return [$data, $channel, $sound];
    }
}
