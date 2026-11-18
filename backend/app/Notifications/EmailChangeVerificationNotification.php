<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sends the one-time code that confirms ownership of a new email address.
 * The account keeps its previous email until the code is confirmed.
 */
class EmailChangeVerificationNotification extends Notification
{
    public function __construct(
        #[\SensitiveParameter] public string $code,
        public int $expiresInMinutes,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Confirm your new email address')
            ->line('Use this code to confirm the new email address on your account:')
            ->line($this->code)
            ->line("The code expires in {$this->expiresInMinutes} minutes.")
            ->line('If you did not request this change, you can ignore this email; your account email will not change.');
    }
}
