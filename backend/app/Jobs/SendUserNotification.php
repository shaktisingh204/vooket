<?php

namespace App\Jobs;

use App\Services\Notifications\NotificationDispatcher;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Delivers one transactional notification: in-app inbox row, push to every
 * active device and optional SMS. Encrypted on the queue because SMS payloads
 * can carry a delivery OTP.
 */
class SendUserNotification implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(
        public int $userId,
        public string $key,
        public array $vars = [],
        public array $options = [],
    ) {}

    public function handle(NotificationDispatcher $dispatcher): void
    {
        $dispatcher->deliver($this->userId, $this->key, $this->vars, $this->options);
    }
}
