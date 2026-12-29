<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Heap;

use PhpParser\Node;
use PhpParser\Node\Expr;

/**
 * How much the source tells about what an expression used as a callable calls.
 */
enum CallableEnum
{
    /** A literal string, which names a function or method where it stands. */
    case Named;
    /** A closure written in place. */
    case Written;
    /** An array of an object or class and a literal method name. */
    case Method;
    /** An array whose method name is computed, or whose items are not certainly in that order. */
    case ComputedMethod;
    /** Any other array, which PHP does not call. */
    case NotCallable;
    /** Anything else, whose value only the execution shows. */
    case Computed;

    /**
     * Classifies an expression.
     *
     * @param Node $callable Expression used as a callable.
     * @return self Kind of callable.
     */
    public static function of(Node $callable): self
    {
        return match (true) {
            $callable instanceof Node\Scalar\String_ => self::Named,
            $callable instanceof Expr\Closure, $callable instanceof Expr\ArrowFunction => self::Written,
            $callable instanceof Expr\Array_ => self::ofItems(array_values(array_filter($callable->items))),
            default => self::Computed,
        };
    }

    /**
     * Classifies an array.
     *
     * @param list<Node\ArrayItem> $items Its items.
     * @return self Kind of callable.
     */
    private static function ofItems(array $items): self
    {
        $ordered = array_filter($items, static fn (Node\ArrayItem $item): bool => $item->unpack || $item->key !== null) === [];

        return match (true) {
            !$ordered => self::ComputedMethod,
            count($items) !== 2 => self::NotCallable,
            $items[1]->value instanceof Node\Scalar\String_ => self::Method,
            default => self::ComputedMethod,
        };
    }
}
