<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sent to a newly created staff/admin user when a contact email was
 * provided at registration — delivers their initial credentials.
 */
class AccountCreatedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        private readonly string $plainPassword,
        private readonly string $roleLabel,
        private readonly ?string $securityQuestion = null,
        private readonly ?string $securityAnswer = null,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject('Your ' . config('app.name') . ' account is ready')
            ->greeting("Hello {$notifiable->name},")
            ->line('An administrator has created an account for you.')
            ->line("Username: **{$notifiable->username}**")
            ->line("Temporary password: **{$this->plainPassword}**")
            ->line("Role: {$this->roleLabel}");

        if ($this->securityQuestion) {
            $mail->line("Security question: **{$this->securityQuestion}**")
                ->line("Security answer: **{$this->securityAnswer}**");
        }

        return $mail
            ->action('Sign in', config('app.url'))
            ->line('Please change your password and security answer after your first sign-in.');
    }
}
