<?php

declare(strict_types=1);

namespace PHPVerify\Solver;

/**
 * Failures of the solver since they were last taken.
 */
final class SolverFailureLog
{
    private int $count = 0;

    private string $first = '';

    /**
     * Records a failure.
     *
     * @param string $reason What the solver reported.
     */
    public function add(string $reason): void
    {
        if ($this->count++ === 0) {
            $this->first = $reason;
        }
    }

    /**
     * Returns the number of failures with the first reason and forgets them.
     *
     * @return array{int, string} Number and first reason.
     */
    public function take(): array
    {
        $failures = [$this->count, $this->first];
        $this->count = 0;
        $this->first = '';

        return $failures;
    }
}
