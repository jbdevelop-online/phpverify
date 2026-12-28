<?php

declare(strict_types=1);

namespace PHPVerify\Generation\Expectation;

use PHPVerify\Generation\Data\ObservedValueData;

/**
 * What a call with concrete arguments is established to do.
 */
interface ExpectationInterface
{
    /**
     * Returns the expectation with the state observed after the call.
     *
     * @param list<ObservedValueData> $state Established values.
     * @return static Expectation.
     */
    public function withState(array $state): static;

    /**
     * Lists what is established about the state after the call.
     *
     * @return list<ObservedValueData> Values in the order in which they are observed.
     */
    public function state(): array;

    /**
     * Describes the expectation.
     *
     * @return string Description.
     */
    public function describe(): string;
}
