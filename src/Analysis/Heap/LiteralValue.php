<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Heap;

use PhpParser\Node;
use PhpParser\Node\Expr;

/**
 * Recognises values that certainly neither are nor hold an object, whatever the called code does with them.
 */
final class LiteralValue
{
    /**
     * Tells whether an expression is a scalar literal or an array of nothing else.
     *
     * @param Node $value Expression.
     * @return bool False for every expression whose value the syntax alone does not show.
     */
    public static function matches(Node $value): bool
    {
        return $value instanceof Node\Scalar || ($value instanceof Expr\Array_
            && array_filter($value->items, static fn (?Node\ArrayItem $item): bool => $item === null || !self::matches($item->value)) === []);
    }
}
