<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Type;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Enum\TypeKindEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Smt\PhpArraySmt;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Smt\ValueSmt;

/**
 * Relates a value of a type for several kinds of values, such as `?int` or `int|string`, to a type for some of them.
 */
final class Refinement
{
    /**
     * Returns a value that is known to be of a narrower type in the representation of that type.
     *
     * @param ExpressionData $value Value.
     * @param TypeInterface $type Type of the value.
     * @return ExpressionData Value of that type with the same safety.
     * @throws UnsupportedException When the type is not narrower.
     */
    public static function as(ExpressionData $value, TypeInterface $type): ExpressionData
    {
        $from = $value->sort;

        return match (true) {
            $from->equals($type) => $value,
            $type instanceof NullType => new ExpressionData($type, SmtBuilder::true(), $value->safe),
            $from instanceof NullableType => $type instanceof NullableType
                ? new ExpressionData($type, SmtBuilder::select($from->nullness($value->term), SmtBuilder::null($type->smtSort()), SmtBuilder::some(self::as($from->withoutNull($value), $type->inner)->term, $type->smtSort())), $value->safe)
                : self::as($from->withoutNull($value), $type),
            $from instanceof AbstractIntStringType => $from->alternatives($value)[$type === SortEnum::Int ? 0 : 1]->requireSort($type),
            $from instanceof ArrayType && $type instanceof ArrayType && $type->value instanceof NeverType => new ExpressionData($type, PhpArraySmt::emptyAs($value->term, $type->value->smtSort()), $value->safe),
            $from instanceof ArrayType && $type instanceof ArrayType => new ExpressionData($type, PhpArraySmt::mapped($value->term, static fn (string $element): string => self::as(new ExpressionData($from->value, $element), $type->value)->term, $type->value->smtSort()), $value->safe),
            $from instanceof UnionType => new ExpressionData($type, self::fromUnion($value, $type), $value->safe),
            default => $value->convertTo($type),
        };
    }

    /**
     * Builds the condition that a value is of a narrower type.
     *
     * @param ExpressionData $value Value.
     * @param TypeInterface $type Type.
     * @return string Boolean SMT term.
     * @throws UnsupportedException When the type is not narrower.
     */
    public static function test(ExpressionData $value, TypeInterface $type): string
    {
        $from = $value->sort;

        return match (true) {
            $from->equals($type) => SmtBuilder::true(),
            $type instanceof NullType => $from->nullness($value->term),
            $type instanceof NullableType => SmtBuilder::or($from->nullness($value->term), self::test($from instanceof NullableType ? $from->withoutNull($value) : $value, $type->inner)),
            $from instanceof NullableType => SmtBuilder::and(SmtBuilder::not($from->nullness($value->term)), self::test($from->withoutNull($value), $type)),
            $from instanceof AbstractIntStringType => $type === SortEnum::Int ? PhpArraySmt::isIntKey($value->term) : SmtBuilder::not(PhpArraySmt::isIntKey($value->term)),
            $from instanceof ArrayType && $type instanceof ArrayType && $type->value instanceof NeverType => $from->falsy($value->term),
            $from instanceof ArrayType && $type instanceof ArrayType => SmtBuilder::and(
                PhpArraySmt::allValues($value->term, static fn (string $element): string => self::test(new ExpressionData($from->value, $element), $type->value)),
                $from->haveFieldsOf($value->term, $type),
            ),
            $from instanceof UnionType => match (true) {
                $type instanceof UnionType => SmtBuilder::or(...array_map(static fn (TypeInterface $member): string => UnionType::isMember($member, $value->term), $type->members)),
                $type instanceof AbstractIntStringType => $from->isOf($value->term, [TypeKindEnum::Int, TypeKindEnum::String]),
                $type instanceof ArrayType => SmtBuilder::and($from->isOf($value->term, [TypeKindEnum::Array]), self::test($from->asArray($value), $type)),
                default => UnionType::isMember($type, $value->term),
            },
            default => throw new UnsupportedException("Unsupported restriction of {$from->name()} to {$type->name()}."),
        };
    }

    /**
     * Writes a value of a union as one of a type that some of its members form.
     *
     * @param ExpressionData $value Value of a union.
     * @param TypeInterface $type Type other than null.
     * @return string SMT term.
     */
    private static function fromUnion(ExpressionData $value, TypeInterface $type): string
    {
        $inner = static fn (TypeInterface $part): string => self::fromUnion($value, $part);

        return match (true) {
            $type instanceof UnionType, $type instanceof OpaqueType => $value->term,
            $type instanceof NullableType => SmtBuilder::select(ValueSmt::is(TypeKindEnum::Null, $value->term), SmtBuilder::null($type->smtSort()), SmtBuilder::some($inner($type->inner), $type->smtSort())),
            $type instanceof AbstractIntStringType => SmtBuilder::select(ValueSmt::is(TypeKindEnum::Int, $value->term), PhpArraySmt::intKey($inner(SortEnum::Int)), PhpArraySmt::plainStringKey($inner(new ByteStringType()))),
            $type instanceof ArrayType => self::as(new ExpressionData(new ArrayType(UnionType::mixed()), UnionType::content($type, $value->term)), new ArrayType($type->value))->term,
            default => UnionType::content($type, $value->term),
        };
    }
}
