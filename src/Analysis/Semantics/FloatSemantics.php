<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Semantics;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Smt\PhpArraySmt;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Smt\SmtTerm;
use PHPVerify\Analysis\Type\FloatType;
use PHPVerify\Analysis\Type\NullableType;

/**
 * Float arithmetic as PHP does it on 64-bit platforms: IEEE 754 doubles, each operation rounded to the nearest, ties to even.
 */
final class FloatSemantics
{
    public const string SORT = '(_ FloatingPoint 11 53)';

    /** Operations by PHP operator. */
    private const array OPERATIONS = ['+' => 'fp.add RNE', '-' => 'fp.sub RNE', '*' => 'fp.mul RNE', '/' => 'fp.div RNE', '<' => 'fp.lt', '<=' => 'fp.leq', '>' => 'fp.gt', '>=' => 'fp.geq'];

    /**
     * Builds the term of a float.
     *
     * @param float $value Any float, also NAN and the infinities.
     * @return string SMT term of exactly this double.
     */
    public static function literal(float $value): string
    {
        if (is_nan($value)) {
            return '(_ NaN 11 53)';
        }
        $bits = implode('', array_map(static fn (string $byte): string => sprintf('%08b', ord($byte)), str_split(pack('E', $value))));

        return SmtBuilder::apply('fp', '#b' . $bits[0], '#b' . substr($bits, 1, 11), '#b' . substr($bits, 12));
    }

    /**
     * Reads the float a literal term denotes.
     *
     * @param string $term SMT term.
     * @return float|null Float, or null for another term.
     */
    public static function value(string $term): ?float
    {
        if (preg_match('/^\(_\s+(\S+)\s+11\s+53\)$/D', $term, $match) === 1) {
            return ['NaN' => NAN, '+oo' => INF, '-oo' => -INF, '+zero' => 0.0, '-zero' => -0.0][$match[1]] ?? null;
        }
        if (preg_match('/^\(fp\s+(#\S+)\s+(#\S+)\s+(#\S+)\)$/D', $term, $match) !== 1) {
            return null;
        }
        $bits = implode('', array_map(static fn (string $part): string => $part[1] === 'b'
            ? substr($part, 2)
            : implode('', array_map(static fn (string $digit): string => sprintf('%04b', hexdec($digit)), str_split(substr($part, 2)))), array_slice($match, 1)));
        $value = strlen($bits) === 64 ? unpack('E', implode('', array_map(static fn (string $byte): string => chr((int) bindec($byte)), str_split($bits, 8)))) : false;

        return is_array($value) && is_float($value[1]) ? $value[1] : null;
    }

    /**
     * Applies a binary arithmetic or comparison operator.
     *
     * @param string $operator PHP operator.
     * @param string $left Float term.
     * @param string $right Float term.
     * @return string Float term, or a Boolean one for a comparison.
     */
    public static function operation(string $operator, string $left, string $right): string
    {
        return SmtBuilder::apply(self::OPERATIONS[$operator] ?? throw new UnsupportedException("Unsupported operator {$operator} of floats."), $left, $right);
    }

    /**
     * Requires a number that is no float to be an int.
     *
     * @param ExpressionData $number Number.
     * @return ExpressionData The int.
     * @throws UnsupportedException When the value may be something else.
     */
    public static function integer(ExpressionData $number): ExpressionData
    {
        return $number->sort instanceof NullableType && $number->sort->inner instanceof FloatType
            ? throw new UnsupportedException("Expected int or float, got {$number->sort->name()}: no test before this excludes null.")
            : $number->requireSort(SortEnum::Int);
    }

    /**
     * Converts a number to a float as PHP does.
     *
     * @param ExpressionData $number Int or float.
     * @return ExpressionData Nearest float.
     * @throws UnsupportedException When the value is no number.
     */
    public static function of(ExpressionData $number): ExpressionData
    {
        if ($number->sort instanceof FloatType) {
            return $number;
        }
        $integer = self::integer($number);
        $value = SmtTerm::integerValue($integer->term);

        return $value !== null
            ? new ExpressionData(new FloatType(), self::literal((float) $value), $integer->safe)
            : new ExpressionData(new FloatType(), "((_ to_fp 11 53) RNE ((_ int2bv 64) {$integer->term}))", SmtBuilder::and($integer->safe, self::fitsInteger($integer->term)));
    }

    /**
     * Converts a float to an int, as `(int)` does where the result is defined.
     *
     * @param ExpressionData $float Float.
     * @return ExpressionData Int without the digits after the point; safe where the float is finite and in the range of int.
     */
    public static function truncated(ExpressionData $float): ExpressionData
    {
        $term = PhpArraySmt::bind([$float->requireSort(new FloatType())->term], static fn (string $f): string => PhpArraySmt::bind(
            ["((_ fp.to_sbv 64) RTZ {$f})"],
            static fn (string $bits): string => "(ite (bvslt {$bits} #x0000000000000000) (- (bv2nat {$bits}) 18446744073709551616) (bv2nat {$bits}))",
        ));
        $inRange = SmtBuilder::and(
            self::operation('>=', $float->term, self::literal(-9223372036854775808.0)),
            self::operation('<', $float->term, self::literal(9223372036854775808.0)),
        );

        return new ExpressionData(SortEnum::Int, $term, SmtBuilder::and($float->safe, $inRange));
    }

    /**
     * Builds the condition that a mathematical integer is an int of PHP, of which the conversion to a float is modelled.
     *
     * @param string $term Integer term.
     * @return string Boolean SMT term.
     */
    private static function fitsInteger(string $term): string
    {
        return SmtBuilder::and(SmtBuilder::apply('<=', SmtBuilder::integer(PHP_INT_MIN), $term), SmtBuilder::apply('<=', $term, SmtBuilder::integer(PHP_INT_MAX)));
    }
}
