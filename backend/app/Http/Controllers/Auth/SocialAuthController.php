<?php

namespace App\Http\Controllers\Auth;

use App\Enums\OAuthDriver;
use App\Events\UserRegistered;
use App\Models\User;
use App\Services\Analytics\Umami;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\InvalidStateException;
use Spatie\GoogleTagManager\GoogleTagManagerFacade as GoogleTagManager;

abstract class SocialAuthController extends AuthController
{
    protected string $driver;

    public function redirect(): mixed
    {
        try {
            // Stateful on purpose: Socialite then binds the flow to this session and refuses
            // a callback whose state it did not issue, which is what stops login CSRF.
            return Socialite::driver($this->driver)->redirect();
        } catch (\Exception $e) {
            report($e);
            logger()->error('Social redirect failed', [
                'provider' => $this->driver,
                'error' => $e->getMessage(),
            ]);

            return redirect()->route('login')->with('error', 'Redirecting to the provider failed. Please try again.');
        }
    }

    public function callback(): RedirectResponse
    {
        // The provider sends the user back with ?error=... instead of a code when they
        // cancel, or when their tenant needs an admin to approve the app first. Socialite
        // would still try to exchange the (missing) code, which the provider rejects.
        if (request()->has('error') || ! request()->filled('code')) {
            return $this->providerDeclined();
        }

        try {
            $socialUser = Socialite::driver($this->driver)->user();

            // An identity we already linked is its own credential. A new one is matched
            // on e-mail, so the provider has to vouch for that address first.
            $alreadyLinked = User::where($this->driver.'_id', $socialUser->getId())->exists();

            if (! $alreadyLinked && ! $this->providerVerifiedEmail($socialUser)) {
                Umami::event('login_failed', ['method' => (string) $this->driver, 'reason' => 'unverified_email']);
                logger()->warning('Social login refused: provider has not verified the e-mail address', [
                    'provider' => $this->driver,
                    'ip' => request()->ip(),
                ]);

                return redirect()
                    ->route('login')
                    ->with('error', 'Your '.Str::ucfirst($this->driver).' account has no verified e-mail address. Verify it with '.Str::ucfirst($this->driver).' first, or sign in with a magic link.');
            }

            if (! User::isAllowedLogin($socialUser->getEmail())) {
                Umami::event('login_failed', ['method' => (string) $this->driver, 'reason' => 'not_allowed']);

                return redirect()
                    ->route('login')
                    ->with('error', 'Your organization or email is not allowed to log in.');
            }

            $user = $this->findOrCreateUser($socialUser);

            return $this->authenticateUser($user);
        } catch (InvalidStateException) {
            // The state in the session is gone: the callback URL was opened a second time
            // (back button, refresh, a link preview bot replaying it). Not a fault to report.
            logger()->info('Social login callback with an unknown or used state', [
                'provider' => $this->driver,
            ]);

            return redirect()
                ->route('login')
                ->with('error', 'Your sign-in with '.Str::ucfirst($this->driver).' expired. Please try again.');
        } catch (\Exception $e) {
            report($e);
            Umami::event('login_failed', ['method' => (string) $this->driver, 'reason' => 'provider_error']);
            logger()->error('Social authentication failed', [
                'provider' => $this->driver,
                'error' => $e->getMessage(),
            ]);

            return redirect()
                ->route('login')
                ->with('error', 'Authentication with '.Str::ucfirst($this->driver).' failed. Please try again.');
        }
    }

    /**
     * The provider returned without an authorization code. This is a user or tenant
     * decision, not a fault on our side, so it is logged but not reported.
     */
    protected function providerDeclined(): RedirectResponse
    {
        $error = (string) request('error', '');
        $description = (string) request('error_description', '');
        $provider = Str::ucfirst($this->driver);

        logger()->info('Social login returned without a code', [
            'provider' => $this->driver,
            'error' => $error,
            'error_description' => Str::limit($description, 300),
        ]);

        $needsAdminConsent = in_array($error, ['consent_required', 'interaction_required'], true)
            || str_contains($description, 'AADSTS65001')
            || str_contains($description, 'AADSTS90094')
            || ($error === 'access_denied' && str_contains(strtolower($description), 'admin'));

        $message = match (true) {
            $needsAdminConsent => 'Your organization requires an administrator to approve Spacepad before you can sign in with '.$provider.'. Ask your IT administrator, or sign in with a magic link.',
            $error === 'access_denied' => 'Sign-in with '.$provider.' was cancelled.',
            default => 'Authentication with '.$provider.' failed. Please try again.',
        };

        return redirect()->route('login')->with('error', $message);
    }

    /**
     * Whether the provider vouches for the e-mail address. An account is matched on that
     * address (findOrCreateUser), so an unverified one would let anybody who can register
     * a provider identity under a victim's address take the victim's account over.
     *
     * Google sends an explicit flag. Microsoft's e-mail is the userPrincipalName, which
     * can only carry a domain verified in that tenant, so it counts as verified.
     */
    protected function providerVerifiedEmail(mixed $socialUser): bool
    {
        if ($this->driver !== OAuthDriver::GOOGLE) {
            return true;
        }

        $raw = $socialUser->getRaw();

        return ($raw['email_verified'] ?? $raw['verified_email'] ?? false) === true;
    }

    protected function findOrCreateUser(mixed $socialUser): User
    {
        // first try to lookup the user by token
        $user = User::where($this->driver.'_id', $socialUser->getId())->first();
        if (empty($user)) {
            // getting here means there is no user connected to this social provider
            // check if this user has logged in using another provider or via email
            $user = User::whereEmail($socialUser->getEmail())->first();

            // if there still is no match, create a new user
            if (empty($user)) {
                $user = $this->createUser($socialUser->getName(), $socialUser->getEmail());

                GoogleTagManager::flashPush([
                    'event' => 'sign_up',
                ]);
                event(new UserRegistered($user));
            }

            // connect user to the social provider
            $user->update([$this->driver.'_id' => $socialUser->getId()]);
        }

        return $user;
    }

    protected function authenticateUser(User $user): RedirectResponse
    {
        auth()->login($user);

        return redirect()->route('dashboard');
    }
}
