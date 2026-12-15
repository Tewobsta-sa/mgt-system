<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sent to super_admins who have a contact email on file when a single
 * account performs an unusual burst of DELETE requests — a possible sign
 * of a compromised account or malicious data destruction.
 */
class AdminBulkDeleteNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        private readonly string $actorName,
        private readonly string $actorUsername,
        private readonly int $deleteCount,
        private readonly int $windowMinutes,
        private readonly ?string $lastUrl,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Suspicious deletion activity detected — ' . config('app.name'))
            ->greeting("Hello {$notifiable->name},")
            ->line("Account **{$this->actorName}** ({$this->actorUsername}) issued {$this->deleteCount} delete operations within {$this->windowMinutes} minutes.")
            ->line("Last request: {$this->lastUrl}")
            ->line('All deletions are recorded in the activity log. If this was not expected, consider disabling the account and reviewing the log.');
    }
}
