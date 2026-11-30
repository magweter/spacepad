<?php

namespace App\Notifications;

use App\Notifications\Messages\SpacepadMail;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells someone that their request to join a workspace was approved.
 */
class WorkspaceJoinApproved extends Notification
{
    use Queueable;

    public function __construct(public string $workspaceName, public string $url) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new SpacepadMail)
            ->subject("You joined {$this->workspaceName} on Spacepad")
            ->title("You joined {$this->workspaceName}")
            ->line("Your request to join {$this->workspaceName} was approved. You see the same rooms, displays and boards as your colleagues now.")
            ->action('Open Spacepad', $this->url)
            ->salutation('Spacepad');
    }
}
