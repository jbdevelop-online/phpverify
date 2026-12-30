<?php

declare(strict_types=1);

namespace PHPVerify\Project;

use RuntimeException;

/**
 * Raised where a short tag follows code inside a string, as in `"{$f(function () { ?><? })}"`, after which the source is not read.
 */
final class NestedTagException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('A short tag follows code inside a string.');
    }
}
