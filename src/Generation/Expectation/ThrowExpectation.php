<?php

declare(strict_types=1);

namespace PHPVerify\Generation\Expectation;

use PHPVerify\Generation\Data\ObservedValueData;

/**
 * The call throws an exception of a declared class.
 */
final readonly class ThrowExpectation extends AbstractExpectation
{
    /**
     * @param string $class Fully qualified class name without leading backslash.
     * @param list<ObservedValueData> $state State after the call.
     */
    public function __construct(public string $class, array $state = [])
    {
        parent::__construct($state);
    }

    /** @inheritDoc */
    public function withState(array $state): static
    {
        return new self($this->class, $state);
    }

    /** @inheritDoc */
    protected function outcome(): string
    {
        return "throws \\{$this->class}";
    }
}
