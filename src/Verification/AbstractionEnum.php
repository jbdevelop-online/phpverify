<?php

declare(strict_types=1);

namespace PHPVerify\Verification;

/**
 * What the symbolic paths of a declaration stand for more loosely than its executions, so that a violation on them need not happen.
 */
enum AbstractionEnum
{
    /** Calls return and change whatever the contracts of the callees allow. */
    case CalleeContracts;
    /** Loops leave any state their invariants allow. */
    case LoopInvariants;
    /** Objects a declaration receives are in any state their classes allow, whether or not an execution reaches it. */
    case SuppliedObjects;
    /** Results of some conversions, such as of a string to a number, are left open. */
    case OpenConversions;

    /**
     * Names what a result relies on.
     *
     * @return string Noun phrase used in messages.
     */
    public function description(): string
    {
        return match ($this) {
            self::CalleeContracts => 'the callee contracts',
            self::LoopInvariants => 'the loop invariants',
            self::SuppliedObjects => 'the state of supplied objects',
            self::OpenConversions => 'results that are only partly modelled, such as conversions of strings to numbers',
        };
    }
}
