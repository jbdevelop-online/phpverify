<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Type;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Semantics\IntegerSemanticsInterface;
use PHPVerify\Analysis\Smt\PhpArraySmt;
use PHPVerify\Analysis\Smt\SmtBuilder;

/**
 * Selects small values of a type by a condition without quantifiers, among which solvers find examples that they do not
 * find among all values. Every selected value is one of the type.
 */
final class ExampleDomain
{
    /** Most elements of an array; those of an array in it are none. */
    private const int ELEMENTS = 8;

    /**
     * Builds the condition of a type's domain, offering solvers small values where all of them need quantifiers.
     *
     * @param ExpressionData $value Value, such as a parameter.
     * @param IntegerSemanticsInterface $integers Integer semantics.
     * @return string Boolean SMT term, which must not be negated.
     */
    public static function of(ExpressionData $value, IntegerSemanticsInterface $integers): string
    {
        $all = $value->sort->domain($value->term, $integers);

        return self::isQuantified($value->sort) ? SmtBuilder::exampled($all, self::small($value->sort, $value->term, $integers, self::ELEMENTS)) : $all;
    }

    /**
     * Tells whether the domain of a type is one that solvers may not find values in: with strings, or arrays inside other values.
     *
     * @param TypeInterface $type Type.
     * @return bool True for strings and unions, and for arrays unless their elements are plain numbers, booleans or cases.
     */
    private static function isQuantified(TypeInterface $type): bool
    {
        return match (true) {
            $type instanceof NullableType => self::isQuantified($type->inner),
            $type instanceof ArrayType => !in_array(NullableType::innerOf($type->value), SortEnum::cases(), true) && !NullableType::innerOf($type->value) instanceof EnumType,
            default => $type instanceof UnionType || $type instanceof ByteStringType,
        };
    }

    /**
     * Builds the condition of small values.
     *
     * @param TypeInterface $type Type.
     * @param string $term Value.
     * @param IntegerSemanticsInterface $integers Integer semantics.
     * @param int $elements Most elements of an array.
     * @return string Boolean SMT term that implies the type's domain.
     */
    private static function small(TypeInterface $type, string $term, IntegerSemanticsInterface $integers, int $elements): string
    {
        return match (true) {
            $type instanceof NullableType => SmtBuilder::or($type->nullness($term), self::small($type->inner, SmtBuilder::nonNull($term), $integers, $elements)),
            $type instanceof ByteStringType => SmtBuilder::and(SmtBuilder::isByteString($term), $integers->domain(SortEnum::Int, SmtBuilder::apply('str.len', $term))),
            $type instanceof ArrayType => SmtBuilder::and(
                PhpArraySmt::wellFormed($term, static fn (string $value): string => self::small($type->value, $value, $integers, 0), $elements),
                $type->haveFieldsOf($term, $type),
            ),
            $type instanceof UnionType => $type->domainOf($term, static fn (TypeInterface $member, string $content): string => self::small($member, $content, $integers, $elements)),
            default => $type->domain($term, $integers),
        };
    }
}
