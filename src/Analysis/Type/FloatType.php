<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Type;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Semantics\FloatSemantics;
use PHPVerify\Analysis\Semantics\IntegerSemanticsInterface;
use PHPVerify\Analysis\Smt\SmtBuilder;

/**
 * PHP's float: an IEEE 754 double with rounding, infinities, NAN and negative zero, never an exact number.
 */
final readonly class FloatType implements TypeInterface
{
    /** @inheritDoc */
    public function name(): string
    {
        return 'float';
    }

    /** @inheritDoc */
    public function smtSort(): string
    {
        return FloatSemantics::SORT;
    }

    /** @inheritDoc */
    public function equals(TypeInterface $other): bool
    {
        return $other instanceof self;
    }

    /** @inheritDoc */
    public function domain(string $term, IntegerSemanticsInterface $integers): string
    {
        return SmtBuilder::true();
    }

    /** @inheritDoc */
    public function nullness(string $term): string
    {
        return SmtBuilder::false();
    }

    /** @inheritDoc */
    public function withoutNull(ExpressionData $value): ExpressionData
    {
        return $value->requireSort($this);
    }

    /** NAN is truthy, and both zeros are falsy. */
    public function falsy(string $term): string
    {
        return SmtBuilder::apply('fp.isZero', $term);
    }

    /** @inheritDoc */
    public function stringValue(string $term): string
    {
        throw new UnsupportedException('Unsupported conversion of a float to a string: its digits are not modelled.');
    }

    /** NAN is identical to nothing, and 0.0 is identical to -0.0. */
    public function identical(string $left, string $right): string
    {
        return SmtBuilder::apply('fp.eq', $left, $right);
    }

    /** @inheritDoc */
    public function accept(ExpressionData $value): ExpressionData
    {
        return $value->requireSort($this);
    }

    /**
     * Tells whether values of a type may be floats or arrays holding some.
     *
     * @param TypeInterface $type Type.
     * @return bool True when they may.
     */
    public static function isPartOf(TypeInterface $type): bool
    {
        return match (true) {
            $type instanceof NullableType => self::isPartOf($type->inner),
            $type instanceof ArrayType => self::isPartOf($type->value),
            $type instanceof UnionType => array_filter($type->members, static fn (TypeInterface $member): bool => $member instanceof OpaqueType || self::isPartOf($member)) !== [],
            default => $type instanceof self,
        };
    }

    /**
     * Tells whether PHP converts an int to a float when it is passed, returned or assigned as a type.
     *
     * @param TypeInterface $type Declared type.
     * @return bool True for a type admitting floats but no ints.
     */
    public static function widensIntegers(TypeInterface $type): bool
    {
        return match (true) {
            $type instanceof NullableType => self::widensIntegers($type->inner),
            $type instanceof UnionType => $type->admits(new self()) && !$type->admits(SortEnum::Int),
            default => $type instanceof self,
        };
    }
}
