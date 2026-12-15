<?php

namespace App\Exceptions\Sso;

use RuntimeException;
use Throwable;

/**
 * Single sign-on didn't go through. The message is for the person signing in;
 * `detail` says what went wrong, for the log and the site admin.
 */
class SsoException extends RuntimeException
{
    public function __construct(string $message, public readonly string $detail = '', ?Throwable $previous = null)
    {
        parent::__construct($message, previous: $previous);
    }

    /** The provider, or what it sent, is at fault: nothing the person can fix. */
    public static function provider(string $detail, ?Throwable $previous = null): self
    {
        return new self(
            __('Single sign-on isn\'t working right now. Try again, and tell your administrator if it keeps happening.'),
            $detail,
            $previous,
        );
    }
}
