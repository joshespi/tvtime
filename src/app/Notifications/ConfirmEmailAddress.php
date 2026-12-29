<?php

namespace App\Notifications;

use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\URL;

/** Laravel's confirmation email, queued so signup doesn't wait on the mail server. */
class ConfirmEmailAddress extends VerifyEmail implements ShouldQueue
{
    use Queueable;

    /** @param  string  $url */
    protected function buildMailMessage($url): MailMessage
    {
        return (new MailMessage)
            ->subject('Confirm your email address')
            ->line('Confirm this address to start using '.config('app.name').'.')
            ->action('Confirm email address', $url)
            ->line('The link works for '.$this->lifetime().' minutes. You can ask for a new one after signing in.')
            ->line("If this wasn't you, you can ignore this email.");
    }

    /**
     * Only the path is signed, to match the route's signed:relative, so a proxy
     * that changes the scheme or host can't break the link.
     */
    protected function verificationUrl($notifiable): string
    {
        return url(URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes($this->lifetime()),
            [
                'id' => $notifiable->getKey(),
                'hash' => sha1($notifiable->getEmailForVerification()),
            ],
            absolute: false,
        ));
    }

    private function lifetime(): int
    {
        return (int) config('auth.verification.expire', 60);
    }
}
