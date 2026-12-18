<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;

class UserVerifyEmailNotification extends Notification
{
    use Queueable;

    public function via(object $notifiable): array { return ['mail']; }

    public function toMail(object $notifiable): MailMessage
    {
        $url = URL::temporarySignedRoute(
            'api.auth.email.verify',
            now()->addMinutes(60),
            ['uuid' => $notifiable->getKey(), 'hash' => sha1($notifiable->getEmailForVerification())],
            false
        );

        $n9neUrl = rtrim((string) config('services.n9ne.url'), '/');
        if ($n9neUrl !== '') {
            $url = $n9neUrl.$url;
        }

        return (new MailMessage)
            ->subject('Verify your N9NE account')
            ->greeting('Welcome to N9NE')
            ->line('Verify your email address to secure your N9NE account.')
            ->action('Verify email address', $url)
            ->line('This link expires in 60 minutes.');
    }
}
