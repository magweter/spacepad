<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A personal Microsoft account (Outlook.com, Hotmail) signed in with the work scopes. Microsoft
 * drops the ".Shared" calendar scopes for those accounts, so the token cannot read a single
 * calendar. The sign-in is asked again with the personal calendar scopes.
 */
class MicrosoftPersonalAccount extends RuntimeException {}
