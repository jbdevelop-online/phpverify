<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Semantics;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\TypeKindEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Smt\PhpArraySmt;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\AbstractIntStringType;
use PHPVerify\Analysis\Type\NullableType;
use PHPVerify\Analysis\Type\UnionType;

/**
 * Tests of which of PHP's types a value has.
 */
final class KindTest
{
    /**
     * Builds the condition that a value is of one of some kinds.
     *
     * @param ExpressionData $value Value of any type.
     * @param list<TypeKindEnum> $kinds Kinds.
     * @return string Boolean SMT term.
     * @throws UnsupportedException When the kind of the values of its type is not known.
     */
    public static function of(ExpressionData $value, array $kinds): string
    {
        $type = $value->sort;
        $has = static fn (TypeKindEnum $kind): string => in_array($kind, $kinds, true) ? SmtBuilder::true() : SmtBuilder::false();
        if ($type instanceof UnionType) {
            return $type->isOf($value->term, $kinds);
        }
        if ($type instanceof NullableType) {
            $inner = self::of($type->withoutNull($value), $kinds);

            return $value->present ? $inner : self::either($type->nullness($value->term), $has(TypeKindEnum::Null), $inner);
        }
        if ($type instanceof AbstractIntStringType) {
            return self::either(PhpArraySmt::isIntKey($value->term), $has(TypeKindEnum::Int), $has(TypeKindEnum::String));
        }

        return $has(TypeKindEnum::of($type) ?? throw new UnsupportedException("Unsupported type test of {$type->name()}."));
    }

    /**
     * Chooses between two conditions, in a form that tells later code what the test excludes.
     *
     * @param string $test Boolean SMT term.
     * @param string $whenTrue Condition where it holds.
     * @param string $whenFalse Condition where it does not.
     * @return string Boolean SMT term.
     */
    private static function either(string $test, string $whenTrue, string $whenFalse): string
    {
        return match (true) {
            $whenTrue === $whenFalse => $whenTrue,
            $whenTrue === SmtBuilder::true() => SmtBuilder::or($test, $whenFalse),
            $whenTrue === SmtBuilder::false() => SmtBuilder::and(SmtBuilder::not($test), $whenFalse),
            default => SmtBuilder::or(SmtBuilder::and($test, $whenTrue), SmtBuilder::and(SmtBuilder::not($test), $whenFalse)),
        };
    }
}
