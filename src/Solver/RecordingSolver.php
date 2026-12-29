<?php

declare(strict_types=1);

namespace PHPVerify\Solver;

/**
 * Solver that records the failures of another one, whose results otherwise look like undecided queries.
 */
final readonly class RecordingSolver implements Solver
{
    /**
     * @param Solver $solver Answers the queries.
     * @param SolverFailureLog $log Receives the failures.
     */
    public function __construct(private Solver $solver, private SolverFailureLog $log) {}

    /** @inheritDoc */
    public function check(array $variables, string $formula): SolverResult
    {
        $result = $this->solver->check($variables, $formula);
        if ($result->failed) {
            $this->log->add($result->diagnostic ?? '');
        }

        return $result;
    }
}
