<?php

namespace App\Support\Sso;

/**
 * Why someone was sent to the identity provider.
 */
enum SsoPurpose: string
{
    /** Sign in. */
    case Login = 'login';

    /** Connect the signed-in account to its identity there. */
    case Link = 'link';

    /** Prove again who is at the keyboard, in place of a password. */
    case Confirm = 'confirm';
}
