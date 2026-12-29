<?php

declare(strict_types=1);

namespace PHPVerify\Generation;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Generation\Exception\GenerationLimitException;
use PHPVerify\Generation\Exception\UndecidedException;
use PHPVerify\Generation\Exception\UnestablishedException;
use PHPVerify\Generation\Value\ValueInterface;

/**
 * Establishes the one value a term has under a condition.
 */
final readonly class ValueEstablisher
{
    /**
     * @param ValueProposer $values Proposes values and decides whether others are possible.
     */
    public function __construct(private ValueProposer $values) {}

    /**
     * Establishes a value.
     *
     * Values of models are only proposals: the complete value is returned when no other one is possible.
     *
     * @param array<string, string> $symbols SMT sort by constant name.
     * @param string $condition Boolean SMT condition.
     * @param ExpressionData $term Term whose value is wanted.
     * @param string $failure Boolean SMT condition under which there is no value, which must be impossible.
     * @return ValueInterface Value of the term wherever the condition holds.
     * @throws UnestablishedException When no or several values are possible, the solver is undecided or the type is unsupported.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    public function establish(array $symbols, string $condition, ExpressionData $term, string $failure = 'false'): ValueInterface
    {
        $value = $this->values->propose($symbols, $condition, $term);
        if ($this->values->isPossible($symbols, SmtBuilder::or($failure, SmtBuilder::and($condition, SmtBuilder::not($value->equals($term)))))) {
            throw new UnestablishedException('the contract does not determine the result');
        }

        return $value;
    }

    /**
     * Decides whether a condition is possible.
     *
     * @param array<string, string> $symbols SMT sort by constant name.
     * @param string $condition Boolean SMT condition.
     * @return bool True when it is.
     * @throws UndecidedException When the solver is undecided.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    public function isPossible(array $symbols, string $condition): bool
    {
        return $this->values->isPossible($symbols, $condition);
    }
}
