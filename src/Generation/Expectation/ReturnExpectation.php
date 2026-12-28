<?php

declare(strict_types=1);

namespace PHPVerify\Generation\Expectation;

use PHPVerify\Generation\Data\ObservedValueData;
use PHPVerify\Generation\Value\ValueInterface;

/**
 * The call returns, and its contract admits no other value than this one.
 */
final readonly class ReturnExpectation extends AbstractExpectation
{
    /**
     * @param ValueInterface|null $value Returned value, or null when it is not compared.
     * @param string $reason Why the value is not compared.
     * @param list<ObservedValueData> $state State after the call.
     */
    public function __construct(public ?ValueInterface $value, public string $reason = '', array $state = [])
    {
        parent::__construct($state);
    }

    /** @inheritDoc */
    public function withState(array $state): static
    {
        return new self($this->value, $this->reason, $state);
    }

    /** @inheritDoc */
    protected function outcome(): string
    {
        return $this->value === null ? 'returns' : 'returns ' . $this->value->code();
    }
}
