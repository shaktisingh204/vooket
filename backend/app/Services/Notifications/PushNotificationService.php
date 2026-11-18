<?php

namespace App\Services\Notifications;

use App\Infrastructure\Interfaces\NotificationProviderInterface;
use App\Infrastructure\Providers\Push\ExpoPushProvider;
use App\Models\PushToken;
use App\Services\Integration\IntegrationManager;
use Illuminate\Support\Facades\Log;

class PushNotificationService
{
    public function __construct(
        protected IntegrationManager $manager,
    ) {}

    /**
     * Push to every active device of a user. Tokens are routed by their
     * provider: Expo tokens go to exp.host, FCM tokens to the configured
     * "push" integration (FCM HTTP v1, or mock in development).
     *
     * @return int number of tokens a provider accepted the send for
     */
    public function sendToUser(int $userId, string $title, string $body, array $data = [], ?array $appIds = null): int
    {
        $query = PushToken::query()->where('user_id', $userId)->deliverable();
        if ($appIds !== null && ! empty($appIds)) {
            $query->whereIn('app_id', $appIds);
        }

        $rows = $query->get(['token', 'provider', 'app_id']);
        if ($rows->isEmpty()) {
            return 0;
        }

        $event = isset($data['event']) && is_string($data['event']) ? $data['event'] : null;

        // Group by provider and by the Android channel/sound the token's app
        // expects for this event (PushChannels), so offer and new-order alerts
        // land on the apps' MAX-importance channels.
        $groups = $rows->groupBy(function ($row) use ($event) {
            $provider = $row->provider ?: PushToken::inferProvider($row->token);
            $route = PushChannels::for($row->app_id, $event);

            return $provider.'|'.$route['channel'].'|'.$route['sound'];
        });

        $total = 0;
        foreach ($groups as $groupKey => $group) {
            [$provider, $channel, $sound] = explode('|', (string) $groupKey, 3);
            $tokens = $group->pluck('token')->all();

            try {
                $driver = $this->providerFor($provider);
                if ($driver->sendPush($tokens, $title, $body, PushChannels::tag($data, $channel, $sound))) {
                    PushToken::query()->whereIn('token', $tokens)->whereNull('disabled_at')->update(['last_used_at' => now()]);
                    $total += count($tokens);
                }
            } catch (\Throwable $e) {
                Log::warning('push.send_to_user_failed', ['user_id' => $userId, 'provider' => $provider, 'error' => $e->getMessage()]);
            }
        }

        return $total;
    }

    public function sendToUsers(array $userIds, string $title, string $body, array $data = [], ?array $appIds = null): int
    {
        $total = 0;
        $unique = array_values(array_unique(array_map('intval', $userIds)));
        foreach ($unique as $userId) {
            $total += $this->sendToUser($userId, $title, $body, $data, $appIds);
        }

        return $total;
    }

    protected function providerFor(string $provider): NotificationProviderInterface
    {
        if ($provider === PushToken::PROVIDER_EXPO) {
            return app()->make(ExpoPushProvider::class, ['config' => ['service' => 'push', 'provider' => 'expo']]);
        }

        return $this->manager->notifications();
    }
}
