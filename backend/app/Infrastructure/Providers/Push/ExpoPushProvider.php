<?php

namespace App\Infrastructure\Providers\Push;

use App\Infrastructure\Interfaces\NotificationProviderInterface;
use App\Infrastructure\Interfaces\TestableProvider;
use App\Infrastructure\Providers\AbstractIntegrationProvider;
use App\Models\Notification;
use App\Services\Notifications\ExpoPushSender;

/**
 * Expo push provider (exp.host). Used for every token registered with
 * provider=expo, independently of the configured FCM provider.
 */
class ExpoPushProvider extends AbstractIntegrationProvider implements NotificationProviderInterface, TestableProvider
{
    public function sendPush(array $tokens, string $title, string $body, array $data = []): bool
    {
        if ($tokens === []) {
            return true;
        }

        return app(ExpoPushSender::class)->send($tokens, $title, $body, $data) > 0;
    }

    public function sendEmail(string $to, string $subject, string $content, array $attachments = []): bool
    {
        throw new \BadMethodCallException('Email is handled by the "email" integration service.');
    }

    public function sendInApp(int $userId, string $title, string $body, array $data = []): bool
    {
        Notification::create([
            'user_id' => $userId,
            'title' => $title,
            'body' => $body,
            'type' => 'push',
            'channel' => 'in_app',
            'data' => $data,
        ]);

        return true;
    }

    public function testConnection(): array
    {
        return ['success' => true, 'message' => 'Expo push service needs no credentials (EXPO_ACCESS_TOKEN optional).'];
    }
}
