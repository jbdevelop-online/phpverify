<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Semantics;

use PHPVerify\Analysis\Compiler\EvaluationContext;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Smt\PhpArraySmt;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Smt\SmtTerm;
use PHPVerify\Analysis\Type\AbstractIntStringType;
use PHPVerify\Analysis\Type\ArrayType;
use PHPVerify\Analysis\Type\ByteStringType;
use PHPVerify\Analysis\Type\FloatType;
use PHPVerify\Analysis\Type\NullableType;
use PHPVerify\Analysis\Type\NullType;
use PHPVerify\Analysis\Type\TypeInterface;
use PHPVerify\Analysis\Type\UnionType;

/**
 * PHP's explicit conversions, as casts and `intval()` apply them.
 *
 * A string is converted exactly where it consists of an optional minus sign and up to 15 digits, or cannot begin a
 * number. The number that begins any other string is left open.
 */
final readonly class Conversion
{
    /** Strings converted exactly: few enough digits for both an int and a float. */
    private const string DIGITS = '(re.++ (re.opt (str.to_re "-")) ((_ re.loop 1 15) (re.range "0" "9")))';

    /** Beginnings of strings that may be numbers. */
    private const string BEGINNING = '(re.++ (re.union (re.range "0" "9") (str.to_re "+") (str.to_re "-") (str.to_re ".") (str.to_re " ") (re.range "\u{9}" "\u{d}")) (re.* re.allchar))';

    /**
     * @param EvaluationContext $evaluation Context that records what is left open.
     */
    public function __construct(private EvaluationContext $evaluation) {}

    /**
     * Converts a value to an int.
     *
     * @param ExpressionData $value Value.
     * @return ExpressionData Int; for a float safe where it is in the range of int.
     * @throws UnsupportedException When the conversion is not modelled.
     */
    public function toInt(ExpressionData $value): ExpressionData
    {
        return $this->converted($value, SortEnum::Int, fn (ExpressionData $single): ExpressionData => match (true) {
            $single->sort === SortEnum::Int => $single,
            $single->sort instanceof FloatType => FloatSemantics::truncated($single),
            $single->sort instanceof ByteStringType => $this->number($single),
            default => new ExpressionData(SortEnum::Int, $this->truthOf($single, 'int', '1', '0'), $single->safe),
        });
    }

    /**
     * Converts a value to a float.
     *
     * @param ExpressionData $value Value.
     * @return ExpressionData Float.
     * @throws UnsupportedException When the conversion is not modelled.
     */
    public function toFloat(ExpressionData $value): ExpressionData
    {
        return $this->converted($value, new FloatType(), fn (ExpressionData $single): ExpressionData => match (true) {
            $single->sort === SortEnum::Int, $single->sort instanceof FloatType => FloatSemantics::of($single),
            $single->sort instanceof ByteStringType => $this->decimal($single),
            default => new ExpressionData(new FloatType(), $this->truthOf($single, 'float', FloatSemantics::literal(1.0), FloatSemantics::literal(0.0)), $single->safe),
        });
    }

    /**
     * Converts a value to a string.
     *
     * @param ExpressionData $value Value.
     * @return ExpressionData String.
     * @throws UnsupportedException When the conversion is not modelled, as for floats, arrays and objects.
     */
    public function toString(ExpressionData $value): ExpressionData
    {
        return new ExpressionData(new ByteStringType(), $value->sort->stringValue($value->term), $value->safe);
    }

    /**
     * Converts a value to an array.
     *
     * @param ExpressionData $value Value.
     * @return ExpressionData The array itself, the empty array for null, and otherwise a list of the value.
     * @throws UnsupportedException When the value may be an object.
     */
    public function toArray(ExpressionData $value): ExpressionData
    {
        $empty = new ExpressionData(ArrayType::empty(), PhpArraySmt::empty(ArrayType::empty()->value->smtSort()));
        $convert = static fn (ExpressionData $single): ExpressionData => match (true) {
            $single->sort instanceof ArrayType => $single,
            $single->sort instanceof NullType => $empty,
            in_array($single->sort, SortEnum::cases(), true), $single->sort instanceof ByteStringType, $single->sort instanceof FloatType => ArrayType::empty()->writeOffset($empty, null, $single),
            default => throw new UnsupportedException("Unsupported conversion of {$single->sort->name()} to an array."),
        };

        return $value->sort instanceof ArrayType ? $value : $this->converted($value, new ArrayType(UnionType::mixed()), $convert);
    }

    /**
     * Converts a value separately for each type it may have.
     *
     * @param ExpressionData $value Value.
     * @param TypeInterface $target Target type.
     * @param \Closure(ExpressionData): ExpressionData $conversion Conversion of a value of a single kind.
     * @return ExpressionData Value of the target type.
     */
    private function converted(ExpressionData $value, TypeInterface $target, \Closure $conversion): ExpressionData
    {
        $type = $value->sort;
        if ($type instanceof UnionType) {
            return $type->distribute($value, static fn (ExpressionData $single): ExpressionData => $conversion($single)->convertTo($target));
        }
        if ($type instanceof AbstractIntStringType) {
            [$integer, $string] = array_map(static fn (ExpressionData $single): ExpressionData => $conversion($single)->convertTo($target), $type->alternatives($value->withoutSafety()));
            $isInteger = PhpArraySmt::isIntKey($value->term);

            return new ExpressionData($target, SmtBuilder::select($isInteger, $integer->term, $string->term), SmtBuilder::and($value->safe, SmtBuilder::implies($isInteger, $integer->safe), SmtBuilder::implies(SmtBuilder::not($isInteger), $string->safe)));
        }
        if ($type instanceof NullableType) {
            $isNull = $value->present ? SmtBuilder::false() : $type->nullness($value->term);
            $inner = $this->converted($type->withoutNull($value)->withoutSafety(), $target, $conversion);

            return new ExpressionData(
                $target,
                $isNull === SmtBuilder::false() ? $inner->term : SmtBuilder::select($isNull, $conversion(NullType::value())->convertTo($target)->term, $inner->term),
                SmtBuilder::and($value->safe, SmtBuilder::implies(SmtBuilder::not($isNull), $inner->safe)),
            );
        }

        return $conversion($value)->convertTo($target);
    }

    /**
     * Converts null, booleans and arrays, which become 0 or 1.
     *
     * @param ExpressionData $value Value of a single kind.
     * @param string $target Target type for messages.
     * @param string $one Term for a truthy value.
     * @param string $zero Term for a falsy value.
     * @return string SMT term.
     */
    private function truthOf(ExpressionData $value, string $target, string $one, string $zero): string
    {
        return $value->sort === SortEnum::Bool || $value->sort instanceof NullType || $value->sort instanceof ArrayType
            ? SmtBuilder::select($value->truth(), $one, $zero)
            : throw new UnsupportedException("Unsupported conversion of {$value->sort->name()} to {$target}.");
    }

    /**
     * Converts a string to an int.
     *
     * @param ExpressionData $string String.
     * @return ExpressionData Int.
     */
    private function number(ExpressionData $string): ExpressionData
    {
        $literal = SmtTerm::stringValue($string->term);
        if ($literal !== null) {
            return new ExpressionData(SortEnum::Int, SmtBuilder::integer((int) $literal), $string->safe);
        }
        $this->evaluation->approximate();
        $open = PhpArraySmt::bind(["(approx_int {$string->term})"], static fn (string $n): string => SmtBuilder::select(
            SmtBuilder::and(SmtBuilder::apply('<=', SmtBuilder::integer(PHP_INT_MIN), $n), SmtBuilder::apply('<=', $n, SmtBuilder::integer(PHP_INT_MAX))),
            $n,
            '0',
        ));

        return new ExpressionData(SortEnum::Int, $this->parsed($string, static fn (string $integer): string => $integer, '0', $open), $string->safe);
    }

    /**
     * Converts a string to a float.
     *
     * @param ExpressionData $string String.
     * @return ExpressionData Float.
     */
    private function decimal(ExpressionData $string): ExpressionData
    {
        $literal = SmtTerm::stringValue($string->term);
        if ($literal !== null) {
            return new ExpressionData(new FloatType(), FloatSemantics::literal((float) $literal), $string->safe);
        }
        $this->evaluation->approximate();
        $exact = static fn (string $integer): string => FloatSemantics::of(new ExpressionData(SortEnum::Int, $integer))->term;

        return new ExpressionData(new FloatType(), PhpArraySmt::bind([$string->term], fn (string $s): string => SmtBuilder::select(
            SmtBuilder::and(SmtBuilder::apply('str.prefixof', '"-"', $s), SmtBuilder::apply('str.in_re', $s, self::DIGITS)),
            "(approx_float {$s})",
            $this->parsed(new ExpressionData(new ByteStringType(), $s), $exact, FloatSemantics::literal(0.0), "(approx_float {$s})"),
        )), $string->safe);
    }

    /**
     * Distinguishes strings by how they begin.
     *
     * @param ExpressionData $string String.
     * @param \Closure(string): string $exact Converts the integer that the digits denote.
     * @param string $zero Result for a string that does not begin with a number.
     * @param string $open Result left open.
     * @return string SMT term.
     */
    private function parsed(ExpressionData $string, \Closure $exact, string $zero, string $open): string
    {
        return PhpArraySmt::bind([$string->term], static fn (string $s): string => SmtBuilder::select(
            SmtBuilder::apply('str.in_re', $s, self::DIGITS),
            $exact(SmtBuilder::select(
                SmtBuilder::apply('str.prefixof', '"-"', $s),
                SmtBuilder::apply('-', SmtBuilder::apply('str.to_int', SmtBuilder::apply('str.substr', $s, '1', SmtBuilder::apply('str.len', $s)))),
                SmtBuilder::apply('str.to_int', $s),
            )),
            SmtBuilder::select(SmtBuilder::apply('str.in_re', $s, self::BEGINNING), $open, $zero),
        ));
    }
}
