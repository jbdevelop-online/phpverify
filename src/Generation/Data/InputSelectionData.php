<?php

declare(strict_types=1);

namespace PHPVerify\Generation\Data;

/**
 * Inputs selected for one function, and what was sought without success.
 */
final readonly class InputSelectionData
{
    /**
     * @param list<InputData> $inputs Distinct inputs satisfying the preconditions.
     * @param list<string> $notes What was not found or not attempted, and why.
     * @param list<OutcomeCoverageData> $outcomes Every outcome sought, and whether an input has it.
     * @param array<string, string> $missed Boolean SMT conditions of the outcomes, and of their boundaries, that may be possible, but not with the objects there are, by description.
     * @param array<string, string> $missedDecisions The same for operands that decide conditions.
     */
    public function __construct(public array $inputs, public array $notes, public array $outcomes = [], public array $missed = [], public array $missedDecisions = []) {}
}
