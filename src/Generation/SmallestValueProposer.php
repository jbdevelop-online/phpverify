<?php

declare(strict_types=1);

namespace PHPVerify\Generation;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Generation\Exception\UnestablishedException;
use PHPVerify\Generation\Value\ScalarValue;

/**
 * Proposes the smallest value a term may have: integers nearest to zero, and strings and arrays of the least length.
 *
 * Relations between values determine such a value where no usual one satisfies them, as `$x % 1000 === 77` or the key
 * of an element do.
 */
final class SmallestValueProposer extends ValueProposer
{
    /** Most characters of a string whose content does not matter. */
    private const int LONGEST = 1024;

    /** Strings of printable characters, preferred to others of the same length. */
    private const string PRINTABLE = '(re.* (re.range " " "~"))';

    /** @inheritDoc */
    protected function integer(array $symbols, string $condition, ExpressionData $term): ScalarValue
    {
        $only = $this->scalar($symbols, $condition, $term);
        if (!$this->isPossible($symbols, SmtBuilder::and($condition, SmtBuilder::not($only->equals($term))))) {
            return $only;
        }
        $within = fn (int $bound): bool => $this->solver->isSatisfiable($symbols, SmtBuilder::and(
            $condition,
            SmtBuilder::apply('<=', SmtBuilder::integer(-$bound), $term->term),
            SmtBuilder::apply('<=', $term->term, SmtBuilder::integer($bound)),
        ));
        $high = is_int($only->value) && $only->value !== PHP_INT_MIN ? abs($only->value) : PHP_INT_MAX;
        $low = 0;
        for ($bound = 1; $bound < $high; $bound = $bound > intdiv(PHP_INT_MAX, 1024) ? PHP_INT_MAX : $bound * 1024) {
            $within($bound) ? $high = $bound : $low = $bound + 1;
        }
        while ($low < $high) {
            $middle = $low + intdiv($high - $low, 2);
            $within($middle) ? $high = $middle : $low = $middle + 1;
        }
        foreach ([$low, -$low] as $value) {
            $smallest = new ScalarValue($value);
            if ($this->solver->isSatisfiable($symbols, SmtBuilder::and($condition, $smallest->equals($term)))) {
                return $smallest;
            }
        }

        throw new UnestablishedException('no integer was found');
    }

    /** @inheritDoc */
    protected function string(array $symbols, string $condition, ExpressionData $term): ScalarValue
    {
        $length = new ExpressionData(SortEnum::Int, SmtBuilder::apply('str.len', $term->term));
        $least = $this->integer($symbols, $condition, $length);
        $plain = new ScalarValue(str_repeat('a', min((int) $least->value, self::LONGEST)));
        if ($this->solver->isSatisfiable($symbols, SmtBuilder::and($condition, $plain->equals($term)))) {
            return $plain;
        }
        $shortest = SmtBuilder::and($condition, $least->equals($length));
        $printable = SmtBuilder::and($shortest, SmtBuilder::apply('str.in_re', $term->term, self::PRINTABLE));

        return $this->scalar($symbols, $this->solver->isSatisfiable($symbols, $printable) ? $printable : $shortest, $term);
    }
}
