<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Semantics;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\FloatType;
use PHPVerify\Analysis\Type\UnionType;

/**
 * Operators on numbers: PHP calculates with ints where both operands are ints, and converts them to floats otherwise.
 */
final class Numbers
{
    /**
     * Applies `+`, `-` or `*`.
     *
     * @param string $operator PHP operator.
     * @param ExpressionData $left Int or float.
     * @param ExpressionData $right Int or float.
     * @param IntegerSemanticsInterface $integers Integer semantics.
     * @return ExpressionData Int, safe where it does not overflow, or float.
     */
    public static function calculated(string $operator, ExpressionData $left, ExpressionData $right, IntegerSemanticsInterface $integers): ExpressionData
    {
        return self::apply($left, $right, static fn (string $l, string $r, string $safe): ExpressionData => $integers->arithmetic(SmtBuilder::apply($operator, $l, $r), $safe), static fn (string $l, string $r, string $safe): ExpressionData => new ExpressionData(new FloatType(), FloatSemantics::operation($operator, $l, $r), $safe));
    }

    /**
     * Compares two numbers with `<`, `<=`, `>` or `>=`.
     *
     * @param string $operator PHP operator.
     * @param ExpressionData $left Int or float.
     * @param ExpressionData $right Int or float.
     * @return ExpressionData Boolean; false when an operand is NAN.
     */
    public static function compared(string $operator, ExpressionData $left, ExpressionData $right): ExpressionData
    {
        return self::apply($left, $right, static fn (string $l, string $r, string $safe): ExpressionData => new ExpressionData(SortEnum::Bool, SmtBuilder::apply($operator, $l, $r), $safe), static fn (string $l, string $r, string $safe): ExpressionData => new ExpressionData(SortEnum::Bool, FloatSemantics::operation($operator, $l, $r), $safe));
    }

    /**
     * Negates a number; PHP multiplies by -1, which for floats changes the sign of zero too.
     *
     * @param ExpressionData $number Int or float.
     * @param IntegerSemanticsInterface $integers Integer semantics.
     * @return ExpressionData Int, safe where it does not overflow, or float.
     */
    public static function negated(ExpressionData $number, IntegerSemanticsInterface $integers): ExpressionData
    {
        return self::single($number, static fn (ExpressionData $int): ExpressionData => $integers->arithmetic(SmtBuilder::apply('-', $int->term), $int->safe), static fn (ExpressionData $float): ExpressionData => new ExpressionData($float->sort, SmtBuilder::apply('fp.neg', $float->term), $float->safe));
    }

    /**
     * Applies an operation of one operand to an int or to a float, whichever it is.
     *
     * @param ExpressionData $number Operand.
     * @param \Closure(ExpressionData): ExpressionData $integer Operation on an int.
     * @param \Closure(ExpressionData): ExpressionData $float Operation on a float.
     * @return ExpressionData Result.
     */
    public static function single(ExpressionData $number, \Closure $integer, \Closure $float): ExpressionData
    {
        return match (true) {
            $number->sort instanceof UnionType => $number->sort->distribute($number, static fn (ExpressionData $single): ExpressionData => self::single($single, $integer, $float)),
            $number->sort instanceof FloatType => $float($number),
            default => $integer($number->requireSort(SortEnum::Int)),
        };
    }

    /**
     * Applies an operation to ints or to floats, whichever the operands are.
     *
     * @param ExpressionData $left Left operand.
     * @param ExpressionData $right Right operand.
     * @param \Closure(string, string, string): ExpressionData $integers Operation on int terms, with the safety of the operands.
     * @param \Closure(string, string, string): ExpressionData $floats Operation on float terms, with the safety of the operands.
     * @return ExpressionData Result.
     */
    public static function apply(ExpressionData $left, ExpressionData $right, \Closure $integers, \Closure $floats): ExpressionData
    {
        foreach ([[$left, $right, false], [$right, $left, true]] as [$value, $other, $swapped]) {
            if ($value->sort instanceof UnionType && ($value->sort->admits(new FloatType()) || !$value->convertsTo(SortEnum::Int))) {
                return $value->sort->distribute($value, static fn (ExpressionData $number): ExpressionData => $swapped ? self::apply($other, $number, $integers, $floats) : self::apply($number, $other, $integers, $floats));
            }
        }
        if (!$left->sort instanceof FloatType && !$right->sort instanceof FloatType) {
            [$left, $right] = [$left->requireSort(SortEnum::Int), $right->requireSort(SortEnum::Int)];

            return $integers($left->term, $right->term, SmtBuilder::and($left->safe, $right->safe));
        }
        [$left, $right] = [FloatSemantics::of($left), FloatSemantics::of($right)];

        return $floats($left->term, $right->term, SmtBuilder::and($left->safe, $right->safe));
    }
}
