<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Heap;

use PhpParser\Node;
use PhpParser\Node\Expr;

/**
 * Recognises values that give code they are passed to neither an object nor something else to call with one.
 */
final class LiteralValue
{
    /**
     * Tells whether an expression is a number, a cast to a number or Boolean, a literal string or an array of nothing else.
     *
     * A string the source does not show may name a function that calls another argument, as call_user_func() does, and
     * so does a literal one naming such a function. One holding a serialized object may become that object.
     *
     * @param Node $value Expression.
     * @return bool False for every expression whose value the syntax alone does not show.
     */
    public static function matches(Node $value): bool
    {
        return match (true) {
            $value instanceof Node\Scalar\String_ => CallbackTable::ofFunction($value->value) === null && preg_match('/[OC]:\+?\d+:"/i', $value->value) !== 1,
            $value instanceof Node\Scalar\InterpolatedString => false,
            $value instanceof Node\Scalar, $value instanceof Expr\Cast\Int_, $value instanceof Expr\Cast\Double, $value instanceof Expr\Cast\Bool_ => true,
            $value instanceof Expr\Array_ => array_filter($value->items, static fn (?Node\ArrayItem $item): bool => $item === null || !self::matches($item->value)) === [],
            default => false,
        };
    }
}
