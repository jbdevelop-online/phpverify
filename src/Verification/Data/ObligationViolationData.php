<?php

declare(strict_types=1);

namespace PHPVerify\Verification\Data;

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
     */
    public function __construct(
        public ObligationEnum $obligation,
        public SolverResult $result,
        public ?string $subject = null,
    ) {}
}
