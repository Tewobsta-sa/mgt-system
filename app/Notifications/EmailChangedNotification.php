<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sent to the OLD email address when an administrator changes a user's
 * account email, so a hijacked mailbox swap can't go unnoticed.
 */
class EmailChangedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        private readonly string $userName,
        private readonly string $newEmail,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Your ' . config('app.name') . ' account email was changed')
            ->greeting("Hello {$this->userName},")
            ->line('An administrator has changed the email address on your account.')
            ->line("New account email: **{$this->newEmail}**")
            ->line('This address will no longer receive account notifications or recovery emails.')
            ->line('If you did not expect this change, please contact your administrator immediately.');
    }
}
