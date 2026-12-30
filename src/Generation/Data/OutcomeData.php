<?php

declare(strict_types=1);

namespace PHPVerify\Generation\Data;

/**
 * One outcome of a function, or one operand that decides a condition on the way to its outcomes.
 */
final readonly class OutcomeData
{
    /**
     * @param string $condition Boolean SMT condition.
     * @param string|null $alone Stronger condition, under which the operand that decides is the only one that does; null when none decides.
     * @param string|null $operand That operand.
     * @param string|null $flipped Boolean SMT condition that the decision is made the other way.
     * @param list<string>|null $outcomes Descriptions of the outcomes a decision may lead to; null for an outcome.
     */
    public function __construct(
        public string $condition,
        public ?string $alone = null,
        public ?string $operand = null,
        public ?string $flipped = null,
        public ?array $outcomes = null,
    ) {}
}
