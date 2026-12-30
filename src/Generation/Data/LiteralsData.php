<?php

declare(strict_types=1);

namespace PHPVerify\Generation\Data;

/**
 * Literals of a function's body and contracts, near which its behaviour is likely to change.
 */
final readonly class LiteralsData
{
    /**
     * @param list<int> $integers Distinct integers in order of appearance.
     * @param list<string> $strings Distinct strings in order of appearance.
     * @param list<float> $floats Distinct floats in order of appearance.
     */
    public function __construct(public array $integers = [], public array $strings = [], public array $floats = []) {}

    /**
     * Adds further literals after these.
     *
     * @param self $others Further literals.
     * @return self Distinct literals of both.
     */
    public function with(self $others): self
    {
        return new self(
            array_values(array_unique([...$this->integers, ...$others->integers])),
            array_values(array_unique([...$this->strings, ...$others->strings])),
            array_values(array_unique([...$this->floats, ...$others->floats])),
        );
    }
}
