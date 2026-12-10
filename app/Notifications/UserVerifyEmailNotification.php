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
            ['uuid' => $notifiable->getKey(), 'hash' => sha1($notifiable->getEmailForVerification())]
        );

        return (new MailMessage)
            ->subject('Verify your AFRIK account')
            ->greeting('Welcome to AFRIK')
            ->line('Verify your email address to secure your AFRIK account.')
            ->action('Verify email address', $url)
            ->line('This link expires in 60 minutes.');
    }
}
