<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sent when an administrator changes a user's password, so the user
 * receives their updated credentials by email.
 */
class PasswordChangedByAdminNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        private readonly string $plainPassword,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Your ' . config('app.name') . ' password was updated')
            ->greeting("Hello {$notifiable->name},")
            ->line('An administrator has updated your account password.')
            ->line("Username: **{$notifiable->username}**")
            ->line("New password: **{$this->plainPassword}**")
            ->action('Sign in', config('app.url'))
            ->line('If you did not expect this change, please contact your administrator.');
    }
}
