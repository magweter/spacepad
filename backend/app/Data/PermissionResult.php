<?php

namespace App\Data;

class PermissionResult
{
    /** The display is paused, by hand or because the free plan keeps one display on. */
    public const DISPLAY_PAUSED = 'display_paused';

    public readonly bool $permitted;

    public readonly ?string $message;

    public readonly ?int $code;

    /** A stable code the app can act on, unlike the message, which may change. */
    public readonly ?string $errorCode;

    /** The display's name, sent with a block so a tablet that starts blocked can still show it. */
    public readonly ?string $displayName;

    public function __construct(bool $permitted, ?string $message = null, ?int $code = null, ?string $errorCode = null, ?string $displayName = null)
    {
        $this->permitted = $permitted;
        $this->message = $message;
        $this->code = $code;
        $this->errorCode = $errorCode;
        $this->displayName = $displayName;
    }
}
