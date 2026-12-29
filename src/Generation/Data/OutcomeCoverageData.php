<?php

declare(strict_types=1);

namespace PHPVerify\Generation\Data;

use PHPVerify\Generation\Enum\CoverageEnum;

/**
 * One way in which a function ends, and whether a test covers it.
 */
final readonly class OutcomeCoverageData
{
    /**
     * @param string $outcome Path and, where it gives different results, the result.
     * @param CoverageEnum $coverage What is known about tests of it.
     * @param InputData|null $input Input that certainly has the outcome, or null.
     */
    public function __construct(public string $outcome, public CoverageEnum $coverage, public ?InputData $input = null) {}

    /**
     * Requires the input to have become a test.
     *
     * @param list<InputData> $tested Inputs of the tests.
     * @return self Unresolved instead of covered when it has not.
     */
    public function among(array $tested): self
    {
        return $this->input === null || in_array($this->input, $tested, true) ? $this : new self($this->outcome, CoverageEnum::Unresolved);
    }
}
