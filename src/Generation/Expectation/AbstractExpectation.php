<?php

declare(strict_types=1);

namespace PHPVerify\Generation\Expectation;

use PhpParser\PrettyPrinter\Standard;
use PHPVerify\Generation\Data\ObservedValueData;

/**
 * Keeps and describes the state after a call.
 */
abstract readonly class AbstractExpectation implements ExpectationInterface
{
    /**
     * @param list<ObservedValueData> $state Established values.
     */
    public function __construct(private array $state) {}

    /** @inheritDoc */
    public function state(): array
    {
        return $this->state;
    }

    /** @inheritDoc */
    public function describe(): string
    {
        $printer = new Standard();
        $values = array_map(static fn (ObservedValueData $observed): string => "{$printer->prettyPrintExpr($observed->expression)} is {$observed->value->code()}", $this->state);

        return $this->outcome() . ($values === [] ? '' : ', then ' . implode(', ', $values));
    }

    /**
     * Describes how the call ends.
     *
     * @return string Description.
     */
    abstract protected function outcome(): string;
}
