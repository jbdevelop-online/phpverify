<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Loop;

use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Data\SymbolicStateData;
use PHPVerify\Analysis\Exception\UnsupportedException;

/**
 * Supplies what the classes of the objects a loop handles guarantee at its head, besides the declared invariant.
 *
 * Optional: a loop contract resolver that does not implement it leaves these guarantees to the declared invariants.
 */
interface LoopObjectResolverInterface
{
    /**
     * Builds what every execution guarantees at the loop head about the class invariants of the objects
     * held by unmodified variables.
     *
     * @param Stmt $loop Loop statement.
     * @param SymbolicStateData $entry State where the loop is entered.
     * @param SymbolicStateData $head State at the head of an arbitrary iteration.
     * @param array<string, true> $modified Variables whose value at the head differs from the one at entry.
     * @return string Boolean SMT term.
     * @throws UnsupportedException When a class invariant is unsupported.
     */
    public function preserved(Stmt $loop, SymbolicStateData $entry, SymbolicStateData $head, array $modified): string;

    /**
     * Builds further conditions that would let the loop be verified without restating them in its invariant. They are
     * not known to hold: the caller assumes them at the head only when it also proves them at entry and on every edge
     * back to the head.
     *
     * @param Stmt $loop Loop statement.
     * @param SymbolicStateData $state State at a checkpoint of the loop.
     * @param array<string, true> $modified Variables whose value at the head differs from the one at entry.
     * @return string Boolean SMT term; true when there are none or the analysis does not try them.
     * @throws UnsupportedException When a class invariant or transition is unsupported.
     */
    public function candidates(Stmt $loop, SymbolicStateData $state, array $modified): string;
}
