<?php

declare(strict_types=1);

namespace PHPVerify;

/**
 * What a counterexample says about running the code.
 */
enum CounterexampleKind: string
{
    /** PHP reaches the failure from these values. */
    case Reachable = 'reachable';

    /** The proof does not exclude these values, but no execution need have them: they follow from what contracts, loop invariants or class invariants leave open. */
    case Symbolic = 'symbolic';
}
