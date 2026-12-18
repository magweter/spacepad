<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\RegisterRequest;
use App\Models\User;
use App\Services\Analytics\Umami;
use App\Support\AuthPageUrls;
use App\Support\MagicLinkMailer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\GoogleTagManager\GoogleTagManagerFacade as GoogleTagManager;

class RegisterController extends Controller
{
    /**
     * Display the login view.
     */
    public function create(): Response
    {
        return Inertia::render('Auth/Login', [
            'mode' => 'register',
            'sentTo' => session('registered') ? session('registered_email') : null,
            'urls' => AuthPageUrls::all(),
        ]);
    }

    /**
     * Handle an incoming authentication request.
     *
     *
     * @throws ValidationException
     */
    public function store(RegisterRequest $request): RedirectResponse
    {
        if (config('settings.disable_email_login')) {
            return redirect()->back()->withErrors(['email' => 'Email registration is disabled.']);
        }

        $data = $request->validated();

        if (! User::isAllowedLogin($data['email'])) {
            return redirect()->back()->withErrors(['email' => 'Your organization or email is not allowed to register.']);
        }

        $user = User::where('email', $data['email'])->first();
        if (! $user) {
            $user = User::factory()->unverified()->create([
                // The name is asked in the first onboarding step; until then the part before
                // the @ stands in, as it does for a login that creates an account.
                'name' => $data['name'] ?? Str::before($data['email'], '@'),
                'email' => $data['email'],
                'terms_accepted_at' => ! config('settings.is_self_hosted') ? now() : null,
                'dpa_accepted_at' => ! config('settings.is_self_hosted') ? now() : null,
            ]);

            GoogleTagManager::flashPush([
                'event' => 'sign_up',
            ]);
        }

        if (! MagicLinkMailer::send($user)) {
            return redirect()->back()->withInput()->withErrors(['email' => MagicLinkMailer::FAILED_MESSAGE]);
        }

        Umami::event('magic_link_sent', ['flow' => 'register'], null, $user);

        return redirect()
            ->back()
            ->with('registered', true)
            ->with('registered_email', $data['email']);
    }

    public function resend(Request $request): RedirectResponse
    {
        $email = strtolower(trim(session('registered_email', '')));

        if (! $email) {
            return redirect()->route('register');
        }

        if (config('settings.disable_email_login')) {
            return redirect()->route('register');
        }

        if (! User::isAllowedLogin($email)) {
            return redirect()->route('register');
        }

        $key = 'resend:'.$email;
        if (RateLimiter::tooManyAttempts($key, 3)) {
            $seconds = RateLimiter::availableIn($key);

            return redirect()->route('register')
                ->with('registered', true)
                ->with('registered_email', $email)
                ->with('error', "Too many resend attempts. Please wait {$seconds} seconds before trying again.");
        }
        RateLimiter::hit($key, 600); // 3 attempts per 10 minutes per email

        $user = User::where('email', $email)->first();
        if ($user) {
            if (! MagicLinkMailer::send($user)) {
                return redirect()->route('register')
                    ->with('registered', true)
                    ->with('registered_email', $email)
                    ->with('error', MagicLinkMailer::FAILED_MESSAGE);
            }

            Umami::event('magic_link_sent', ['flow' => 'resend'], null, $user);
        }

        return redirect()->route('register')
            ->with('registered', true)
            ->with('registered_email', $email)
            ->with('success', 'Email resent! Check your inbox (and spam folder).');
    }
}
