<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sent to a user (when a contact email is on file) when security-relevant
 * activity happens on their account: sign-in from an unrecognized location,
 * too many failed login attempts, replayed session tokens, or a
 * self-service password reset.
 */
class SuspiciousActivityNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public const EVENT_NEW_DEVICE_LOGIN = 'new_device_login';
    public const EVENT_LOGIN_LOCKOUT = 'login_lockout';
    public const EVENT_SESSION_COMPROMISED = 'session_compromised';
    public const EVENT_PASSWORD_RESET = 'password_reset';

    public function __construct(
        private readonly string $event,
        private readonly array $context = [],
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $appName = config('app.name');
        $ip = $this->context['ip'] ?? 'unknown';
        $agent = $this->context['user_agent'] ?? 'unknown device';
        $time = $this->context['time'] ?? now()->toDateTimeString();

        $mail = (new MailMessage)->greeting("Hello {$notifiable->name},");

        return match ($this->event) {
            self::EVENT_NEW_DEVICE_LOGIN => $mail
                ->subject("New sign-in to your {$appName} account")
                ->line('Your account was just signed in to from a location we haven\'t seen before.')
                ->line("IP address: {$ip}")
                ->line("Device: {$agent}")
                ->line("Time: {$time}")
                ->line('If this was you, no action is needed. If it wasn\'t, sign in and change your password immediately, then inform an administrator.'),
            self::EVENT_LOGIN_LOCKOUT => $mail
                ->subject("Sign-in attempts blocked on your {$appName} account")
                ->line('We detected 5 or more failed sign-in attempts on your account, so further attempts are temporarily blocked.')
                ->line("IP address: {$ip}")
                ->line("Time: {$time}")
                ->line('If this was you, wait a few minutes and try again. If it wasn\'t, consider changing your password once you sign in.'),
            self::EVENT_SESSION_COMPROMISED => $mail
                ->subject("Security alert: your {$appName} sessions were signed out")
                ->line('We detected reuse of an expired session token, which can indicate your session was stolen. As a precaution we signed out all sessions on your account.')
                ->line("IP address: {$ip}")
                ->line("Time: {$time}")
                ->line('Please sign in again and change your password as soon as possible.'),
            self::EVENT_PASSWORD_RESET => $mail
                ->subject("Your {$appName} password was reset")
                ->line('Your password was just changed using the security-question reset flow.')
                ->line("IP address: {$ip}")
                ->line("Time: {$time}")
                ->line('If this wasn\'t you, contact an administrator immediately — your security question may be compromised.'),
            default => $mail
                ->subject("Security notice for your {$appName} account")
                ->line('Security-relevant activity was detected on your account.')
                ->line("IP address: {$ip}")
                ->line("Time: {$time}"),
        };
    }
}
