<?php

use App\Models\User;
use App\Notifications\MagicLoginNotification;
use App\Support\MagicLinkMailer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\Mailer\Exception\TransportException;

uses(RefreshDatabase::class);

/**
 * The login link is mailed inside the request. A mail server that times out used to
 * end in an error page on /login (SPACEPAD-4N); the form now says to try again.
 */
function mailServerDown(int &$attempts): void
{
    Notification::shouldReceive('send')->andReturnUsing(function () use (&$attempts) {
        $attempts++;
        throw new TransportException('Connection could not be established with host "smtp.example.com:2525"');
    });
}

test('a mail server that does not answer gives a form error instead of a server error', function () {
    $attempts = 0;
    mailServerDown($attempts);
    $user = User::factory()->active()->create();

    $this->from(route('login'))
        ->post(route('login.store'), ['email' => $user->email])
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors(['email' => MagicLinkMailer::FAILED_MESSAGE])
        ->assertSessionMissing('sent_to');

    expect($attempts)->toBe(2);
});

test('registering while the mail server is down keeps the person on the form', function () {
    $attempts = 0;
    mailServerDown($attempts);

    $this->from(route('register'))
        ->post(route('register.store'), ['email' => 'new@example.com', 'name' => 'New', 'terms' => true])
        ->assertRedirect(route('register'))
        ->assertSessionHasErrors(['email' => MagicLinkMailer::FAILED_MESSAGE])
        ->assertSessionMissing('registered');
});

test('a single hiccup is retried and the link still goes out', function () {
    $user = User::factory()->active()->create();
    $attempts = 0;

    Notification::shouldReceive('send')->twice()->andReturnUsing(function ($notifiable, $notification) use (&$attempts) {
        expect($notification)->toBeInstanceOf(MagicLoginNotification::class);
        if (++$attempts === 1) {
            throw new TransportException('timed out');
        }
    });

    $this->from(route('login'))
        ->post(route('login.store'), ['email' => $user->email])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('sent_to', $user->email);
});
