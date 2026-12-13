<?php

namespace App\Notifications;

use App\Notifications\Messages\SpacepadMail;
use App\Support\MagicLoginLink;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class MagicLoginNotification extends Notification
{
    use Queueable;

    /**
     * Create a new notification instance.
     */
    public function __construct(public string $loginUrl)
    {
        //
    }

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        return (new SpacepadMail)
            ->subject('Your sign-in link for '.config('app.name'))
            ->title('Your sign-in link')
            ->line('Use the button below to sign in to '.config('app.name').'.')
            ->action('Log in to '.config('app.name'), $this->loginUrl)
            ->line('This link works once and expires in '.MagicLoginLink::LIFETIME_MINUTES.' minutes.')
            ->line('If you didn\'t request this login link, you can safely ignore this email.')
            ->salutation('Best regards,');
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            //
        ];
    }
}
