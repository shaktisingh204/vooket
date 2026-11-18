<?php

namespace App\Infrastructure\Providers\Push;

use App\Infrastructure\Interfaces\NotificationProviderInterface;
use App\Infrastructure\Interfaces\TestableProvider;
use App\Infrastructure\Providers\AbstractIntegrationProvider;
use App\Models\Notification;
use App\Services\Notifications\FcmV1Sender;

/**
 * Firebase Cloud Messaging provider (FCM HTTP v1, service-account OAuth).
 */
class FirebasePushProvider extends AbstractIntegrationProvider implements NotificationProviderInterface, TestableProvider
{
    public function sendPush(array $tokens, string $title, string $body, array $data = []): bool
    {
        if ($tokens === []) {
            return true;
        }

        return $this->sender()->send($tokens, $title, $body, $data) > 0;
    }

    protected function sender(): FcmV1Sender
    {
        return new FcmV1Sender((array) ($this->config['credentials'] ?? []));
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
        $ok = $this->sender()->isConfigured();

        return [
            'success' => $ok,
            'message' => $ok
                ? 'Firebase service account present.'
                : 'Firebase service account missing (FIREBASE_CREDENTIALS or FIREBASE_PROJECT_ID/CLIENT_EMAIL/PRIVATE_KEY).',
        ];
    }
}
