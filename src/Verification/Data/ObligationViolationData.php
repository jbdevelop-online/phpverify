<?php

declare(strict_types=1);

namespace PHPVerify\Verification\Data;

use PHPVerify\Analysis\Data\OperationData;
use PHPVerify\Analysis\Enum\ObligationEnum;
use PHPVerify\Solver\SolverResult;

/**
 * A proof obligation that could not be shown unreachable.
 */
final readonly class ObligationViolationData
{
    /**
     * @param ObligationEnum $obligation Property that could not be established.
     * @param SolverResult $result Solver outcome, possibly with a counterexample.
     * @param string|null $subject What the violated property concerns, when it is known.
     * @param int|null $line Line of the statement or operation violating it, when it is known.
     * @param OperationData|null $operation Operation violating operation safety, when it is known.
     * @param string|null $condition Boolean SMT condition that $result found reachable; null when it is undecided.
     */
    public function __construct(
        public ObligationEnum $obligation,
        public SolverResult $result,
        public ?string $subject = null,
        public ?int $line = null,
        public ?OperationData $operation = null,
        public ?string $condition = null,
    ) {}
}
