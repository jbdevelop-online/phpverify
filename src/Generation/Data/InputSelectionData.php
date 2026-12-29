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
     * @param list<string> $missed Boolean SMT conditions of the outcomes that may be possible, but not with the objects there are.
     */
    public function __construct(public array $inputs, public array $notes, public array $outcomes = [], public array $missed = []) {}
}
