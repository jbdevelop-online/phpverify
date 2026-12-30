<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler;

use PhpParser\Node\Expr;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\OperationData;
use PHPVerify\Analysis\Data\SymbolicStateData;
use PHPVerify\Analysis\Smt\SmtBuilder;

/**
 * The conditions under which the code being compiled is evaluated: the precondition, the path of the state and the
 * tests of the conditional expressions around it. It is the single authority for what these exclude.
 */
final class EvaluationContext
{
    private string $precondition = 'true';

    private ?SymbolicStateData $state = null;

    /** @var list<string> */
    private array $tests = [];

    /** @var list<OperationData> */
    private array $operations = [];

    private bool $approximates = false;

    private int $openValues = 0;

    /**
     * Starts an analysis.
     *
     * @param string $precondition Boolean SMT condition under which all its code is evaluated.
     */
    public function begin(string $precondition): void
    {
        $this->precondition = $precondition;
        $this->operations = [];
        $this->approximates = false;
        $this->openValues = 0;
    }

    /**
     * Returns the state being evaluated.
     *
     * @return SymbolicStateData|null State, or null outside inState(), as for contracts.
     */
    public function state(): ?SymbolicStateData
    {
        return $this->state;
    }

    /**
     * Runs a compilation in a state.
     *
     * @template T
     * @param SymbolicStateData $state State whose variables the compilation reads.
     * @param \Closure(): T $compilation Compilation to run.
     * @return T Result of the compilation.
     */
    public function inState(SymbolicStateData $state, \Closure $compilation): mixed
    {
        $outer = $this->state;
        $this->state = $state;
        try {
            return $compilation();
        } finally {
            $this->state = $outer;
        }
    }

    /**
     * Runs the compilation of a branch that is evaluated only where a test holds.
     *
     * @template T
     * @param string $test Boolean SMT term.
     * @param \Closure(): T $compilation Compilation to run.
     * @return T Result of the compilation.
     */
    public function assuming(string $test, \Closure $compilation): mixed
    {
        $this->tests[] = $test;
        try {
            return $compilation();
        } finally {
            array_pop($this->tests);
        }
    }

    /**
     * Lists what holds wherever the code being compiled is evaluated.
     *
     * @return list<string> Boolean SMT terms.
     */
    public function facts(): array
    {
        return [$this->precondition, $this->state->path ?? SmtBuilder::true(), ...$this->tests];
    }

    /**
     * Records that a value is only partly modelled, so that a violation may not happen in PHP.
     */
    public function approximate(): void
    {
        $this->approximates = true;
    }

    /**
     * Numbers a value that may differ each time PHP evaluates the code, such as the current time.
     *
     * @return int|null Number of no other value of the analysis, or null outside inState(), as for contracts, which state facts that hold at any time.
     */
    public function nextOpenValue(): ?int
    {
        return $this->state === null ? null : ++$this->openValues;
    }

    /**
     * Tells whether approximate() has been called since the analysis began.
     *
     * @return bool True when it has.
     */
    public function approximates(): bool
    {
        return $this->approximates;
    }

    /**
     * Records an operation of the state being evaluated when PHP evaluates it as modelled only under a condition.
     *
     * @param Expr $node Operation.
     * @param ExpressionData $value Its compiled value.
     */
    public function record(Expr $node, ExpressionData $value): void
    {
        if ($this->state !== null && !$value->isSafe()) {
            $this->operations[] = new OperationData($node, [$this->state->path, ...$this->tests], $value->safe);
        }
    }

    /**
     * Lists the operations recorded since the analysis started.
     *
     * @return list<OperationData> Operations in evaluation order, operands before the operation using them.
     */
    public function operations(): array
    {
        return $this->operations;
    }
}
