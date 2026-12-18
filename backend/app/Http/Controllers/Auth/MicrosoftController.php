<?php

namespace App\Http\Controllers\Auth;

use App\Enums\OAuthDriver;
use Illuminate\Http\RedirectResponse;

class MicrosoftController extends SocialAuthController
{
    protected string $driver = OAuthDriver::MICROSOFT;

    public function redirect(): mixed
    {
        return parent::redirect();
    }

    public function callback(): RedirectResponse
    {
        return parent::callback();
    }
}
