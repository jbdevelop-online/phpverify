<?php

declare(strict_types=1);

namespace PHPVerify\Project;

use RuntimeException;

/**
 * Raised where a short tag follows code inside a string, as in `"{$f(function () { ?><? })}"`, so that it cannot be told how PHP reads what follows.
 */
final class NestedTagException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('A short tag follows code inside a string.');
    }
}
