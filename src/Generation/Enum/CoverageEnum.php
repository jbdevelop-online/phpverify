<?php

declare(strict_types=1);

namespace PHPVerify\Generation\Enum;

/**
 * What is known about tests of one outcome of a function.
 */
enum CoverageEnum: string
{
    /** A generated test ends with the outcome. */
    case Covered = 'covered';

    /** No input the preconditions allow has the outcome. */
    case Unreachable = 'unreachable';

    /** No test has the outcome, and it is not known to be unreachable. */
    case Unresolved = 'unresolved';
}
