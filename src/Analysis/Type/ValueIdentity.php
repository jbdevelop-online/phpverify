<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Type;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Enum\TypeKindEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Smt\PhpArraySmt;
use PHPVerify\Analysis\Smt\SmtBuilder;

/**
 * PHP's identity (`===`) of two values of any types.
 */
final class ValueIdentity
{
    /**
     * Builds the condition that two values are identical.
     *
     * @param ExpressionData $left One value.
     * @param ExpressionData $right Other value.
     * @return string Boolean SMT term.
     * @throws UnsupportedException When it depends on what is not modelled of the values.
     */
    public static function of(ExpressionData $left, ExpressionData $right): string
    {
        return match (true) {
            $right->sort instanceof NullType => $left->sort->nullness($left->term),
            $left->sort instanceof NullType => $right->sort->nullness($right->term),
            $left->sort instanceof UnionType => self::ofUnion($left->sort, $left, $right),
            $right->sort instanceof UnionType => self::ofUnion($right->sort, $right, $left),
            self::areOfDifferentKinds($left->sort, $right->sort) => SmtBuilder::false(),
            default => self::ofRelated(self::withoutFields($left), self::withoutFields($right)),
        };
    }

    /**
     * Compares a value that may be of several types.
     *
     * @param UnionType $type Its type.
     * @param ExpressionData $value Value.
     * @param ExpressionData $other Value to compare with.
     * @return string Boolean SMT term.
     */
    private static function ofUnion(UnionType $type, ExpressionData $value, ExpressionData $other): string
    {
        $ways = [];
        foreach ($type->members as $member) {
            if ($member === SortEnum::Bool && $type->boolean !== null && in_array($other->term, [SmtBuilder::true(), SmtBuilder::false()], true)) {
                $ways[] = $other->sort === $member && $other->term === SmtBuilder::boolean($type->boolean) ? UnionType::isMember($member, $value->term) : SmtBuilder::false();
                continue;
            }
            $isEnum = $member instanceof OpaqueType && $member->kind === TypeKindEnum::Object && $other->sort instanceof EnumType;
            $identical = $isEnum
                ? SmtBuilder::apply('=', $value->term, UnionType::mixed()->accept($other)->term)
                : self::of($type->member($value, $member), $other);
            $ways[] = $identical === SmtBuilder::false() || $isEnum ? $identical : SmtBuilder::and(UnionType::isMember($member, $value->term), $identical);
        }

        return SmtBuilder::or(...$ways);
    }

    /**
     * Compares two values whose types have common values or a known relation.
     *
     * @param ExpressionData $left One value.
     * @param ExpressionData $right Other value.
     * @return string Boolean SMT term.
     */
    private static function ofRelated(ExpressionData $left, ExpressionData $right): string
    {
        $accepts = static fn (ExpressionData $value, ExpressionData $by): bool => $value->convertsTo($by->sort);
        if (!$accepts($right, $left) && !$accepts($left, $right)) {
            $known = ($left->sort instanceof IdentityComparableInterface ? $left->sort->identicalTo($left->term, $right) : null)
                ?? ($right->sort instanceof IdentityComparableInterface ? $right->sort->identicalTo($right->term, $left) : null);
            if ($known !== null) {
                return $known;
            }
        }
        foreach ([[$left, $right], [$right, $left]] as [$array, $empty]) {
            if ($array->sort instanceof ArrayType && $empty->sort->equals(ArrayType::empty())) {
                return SmtBuilder::apply('=', PhpArraySmt::count($array->term), '0');
            }
        }
        $common = $accepts($right, $left) || !$accepts($left, $right) ? $left->sort : $right->sort;

        return $common->identical($left->convertTo($common)->term, $right->convertTo($common)->term);
    }

    /**
     * Tells whether no value is of both types.
     *
     * @param TypeInterface $left One type.
     * @param TypeInterface $right Other type.
     * @return bool True for types without a kind in common.
     */
    private static function areOfDifferentKinds(TypeInterface $left, TypeInterface $right): bool
    {
        [$left, $right] = [TypeKindEnum::possible($left), TypeKindEnum::possible($right)];

        return $left !== null && $right !== null && array_filter($left, static fn (TypeKindEnum $kind): bool => in_array($kind, $right, true)) === [];
    }

    /**
     * Forgets what is known of single keys of an array, in which two arrays to compare may differ.
     *
     * @param ExpressionData $value Value.
     * @return ExpressionData Same value.
     */
    private static function withoutFields(ExpressionData $value): ExpressionData
    {
        $inner = NullableType::innerOf($value->sort);
        if (!$inner instanceof ArrayType) {
            return $value;
        }

        return $value->convertTo($value->sort instanceof NullableType ? new NullableType($inner->withoutFields()) : $inner->withoutFields());
    }
}
