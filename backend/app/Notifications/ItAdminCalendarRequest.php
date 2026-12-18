<?php

namespace App\Notifications;

use App\Notifications\Messages\SpacepadMail;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Asks an IT admin to connect the room calendars, sent by someone setting up a display without
 * the admin rights to do it themselves. Explains what Spacepad reads and links to the consent.
 */
class ItAdminCalendarRequest extends Notification
{
    use Queueable;

    public function __construct(
        public string $requesterName,
        public string $requesterEmail,
        public string $workspaceName,
        public ?string $microsoftConsentUrl,
        public string $setupUrl,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new SpacepadMail)
            ->subject("{$this->requesterName} asked you to connect Spacepad to your room calendars")
            ->preheader('Spacepad needs an admin to read the room calendars. This is what it reads and keeps.')
            ->replyTo($this->requesterEmail, $this->requesterName)
            ->workspace($this->workspaceName)
            ->label('Needs an admin', 'attention')
            ->title("{$this->requesterName} asked you to connect the room calendars")
            ->line("{$this->requesterName} is setting up Spacepad room displays for {$this->workspaceName}. Connecting the room calendars needs an admin account, so they asked you.")
            ->details([
                'Purpose' => 'Room status on a tablet at each room',
                'Reads' => 'Only the room calendars you allow',
                'Stores' => "Today's bookings, deleted at the end of the day",
                'Writes' => 'Bookings, only when booking on a display is on',
                'Requested by' => "{$this->requesterName}, {$this->requesterEmail}",
            ]);

        if ($this->microsoftConsentUrl) {
            $mail->action('Approve for Microsoft 365', $this->microsoftConsentUrl)
                ->line('Approving for Microsoft 365 asks you to sign in with an admin account and shows each permission before you agree. For Google Workspace or CalDAV, sign in to Spacepad with an admin account and connect the calendar there.');
        } else {
            $mail->action('Connect the calendars', $this->setupUrl)
                ->line('Sign in to Spacepad with an admin account and connect the calendar there.');
        }

        return $mail
            ->line("Questions? Reply to this email to reach {$this->requesterName}.")
            ->why("You receive this because {$this->requesterName} entered your address in Spacepad.");
    }
}
