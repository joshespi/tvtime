<?php

namespace App\Notifications\Concerns;

use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\URL;
use Symfony\Component\Mime\Email;

/** For alert emails: a way to turn them off without signing in. */
trait HasUnsubscribeLink
{
    /** Adds the visible link and the RFC 8058 one-click headers to an alert email. */
    protected function withUnsubscribeLink(MailMessage $mail, User $user): MailMessage
    {
        // No expiry: the link has to work however old the email is. Only the
        // path is signed, to match the route's signed:relative.
        $url = url(URL::signedRoute('unsubscribe.show', ['user' => $user], absolute: false));

        return $mail
            ->line("[Turn off email alerts]({$url})")
            ->withSymfonyMessage(function (Email $message) use ($url) {
                $message->getHeaders()->addTextHeader('List-Unsubscribe', "<{$url}>");
                $message->getHeaders()->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
            });
    }
}
