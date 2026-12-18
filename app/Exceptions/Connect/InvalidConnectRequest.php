<?php

namespace App\Exceptions\Connect;

use App\Support\Connect\ConnectRequestValidator;
use RuntimeException;

/**
 * A connect link that can't be used ({@see ConnectRequestValidator}). The
 * messages say what is wrong with it, for the page shown in its place: the
 * browser is never sent to an address from a link that failed.
 */
class InvalidConnectRequest extends RuntimeException
{
    /**
     * @param  list<string>  $problems
     */
    public function __construct(public readonly array $problems)
    {
        parent::__construct(implode(' ', $problems));
    }
}
