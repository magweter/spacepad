<?php

namespace App\Notifications\Messages;

use Illuminate\Notifications\Messages\MailMessage;

/**
 * Every Spacepad email: Laravel's MailMessage (subject, greeting, lines, action) drawn with the
 * Spacepad layout from the design prototype (resources/views/emails/notification.blade.php)
 * instead of Laravel's default theme. The extras below are optional.
 */
class SpacepadMail extends MailMessage
{
    public function __construct()
    {
        $this->view(['html' => 'emails.notification', 'text' => 'emails.notification-text']);
    }

    /** The headline. Without one the greeting is used. */
    public function title(string $title): static
    {
        $this->viewData['title'] = $title;

        return $this;
    }

    /** The line an inbox shows next to the subject. */
    public function preheader(string $text): static
    {
        $this->viewData['preheader'] = $text;

        return $this;
    }

    /** A small label above the headline. Tone: neutral | attention | success | danger. */
    public function label(string $text, string $tone = 'neutral'): static
    {
        $this->viewData['label'] = ['text' => $text, 'tone' => $tone];

        return $this;
    }

    /** The workspace the email is about, shown next to the logo. */
    public function workspace(?string $name): static
    {
        $this->viewData['workspace'] = $name;

        return $this;
    }

    /**
     * Facts as label and value rows, drawn after the intro lines.
     *
     * @param  array<string, string>  $rows
     */
    public function details(array $rows): static
    {
        $this->viewData['details'] = $rows;

        return $this;
    }

    /** A second, quieter button next to the main action. */
    public function secondaryAction(string $text, string $url): static
    {
        $this->viewData['secondaryAction'] = ['text' => $text, 'url' => $url];

        return $this;
    }

    /** Why the person gets this email, in the footer. */
    public function why(string $text): static
    {
        $this->viewData['why'] = $text;

        return $this;
    }
}
