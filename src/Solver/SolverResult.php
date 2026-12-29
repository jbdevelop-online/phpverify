<?php

declare(strict_types=1);

namespace PHPVerify\Solver;

/**
 * Answer of a solver to one query.
 */
final readonly class SolverResult
{
    /**
     * @param SolverStatus $status Answer; Unknown when there is none.
     * @param string|null $model Values of the declared constants when satisfiable.
     * @param string|null $diagnostic What the solver reported about a missing answer or model.
     * @param bool $failed Whether the solver did not work, as opposed to leaving the query undecided.
     */
    public function __construct(
        public SolverStatus $status,
        public ?string $model = null,
        public ?string $diagnostic = null,
        public bool $failed = false,
    ) {}
}
