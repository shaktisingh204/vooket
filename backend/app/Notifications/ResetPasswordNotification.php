<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Password reset link for the customer app.
 *
 * Laravel's stock ResetPassword notification builds a URL for the `password.reset`
 * web route, which this API-only application does not serve. The link is
 * therefore built from the configured PASSWORD_RESET_URL (the customer app deep
 * link by default) so the email always opens the correct client.
 */
class ResetPasswordNotification extends Notification
{
    /**
     * Create a new notification instance.
     *
     * The raw token is only ever held in memory for the lifetime of this
     * notification and is written to the database only in hashed form by
     * Laravel's database token repository.
     */
    public function __construct(
        #[\SensitiveParameter] public string $token,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $url = $this->resetUrl($notifiable);
        $expiry = (int) config('auth.passwords.users.expire', 60);

        return (new MailMessage)
            ->subject('Reset your '.config('app.name', 'Vooket').' password')
            ->greeting("Hello {$notifiable->name},")
            ->line('We received a request to reset the password for your '.config('app.name', 'Vooket').' account.')
            ->action('Reset Password', $url)
            ->line("This link will expire in {$expiry} minutes and can only be used once.")
            ->line('If you did not request a password reset, you can safely ignore this email.');
    }

    /**
     * Build the reset URL from server-side configuration.
     *
     * The base comes from `frontend.password_reset_url` (PASSWORD_RESET_URL),
     * which defaults to the customer app deep link. It is never derived from
     * the incoming request, which prevents an attacker from poisoning the link
     * with their own host (no open redirect).
     */
    protected function resetUrl(object $notifiable): string
    {
        $base = trim((string) config('frontend.password_reset_url'));

        if ($base === '') {
            $base = rtrim((string) config('frontend.customer_web_url'), '/').'/auth/reset-password';
        }

        $separator = str_contains($base, '?') ? '&' : '?';

        return $base.$separator.http_build_query([
            'token' => $this->token,
            'email' => $notifiable->email,
        ]);
    }
}
