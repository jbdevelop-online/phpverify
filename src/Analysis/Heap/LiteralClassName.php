<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Heap;

use PhpParser\Node;
use PhpParser\Node\Expr;

/**
 * Class names that an expression certainly yields as a string.
 */
final class LiteralClassName
{
    /**
     * Reads a class name.
     *
     * @param Expr $value Name-resolved expression.
     * @return string|null Lower-case name without a leading backslash; null for anything but a literal string and `Name::class`, such as another constant of a class, whose value may be any name.
     */
    public static function of(Expr $value): ?string
    {
        return match (true) {
            $value instanceof Node\Scalar\String_ => strtolower(ltrim($value->value, '\\')),
            $value instanceof Expr\ClassConstFetch && $value->class instanceof Node\Name && !$value->class->isSpecialClassName() && $value->name instanceof Node\Identifier && $value->name->toLowerString() === 'class' => $value->class->toLowerString(),
            default => null,
        };
    }
}
