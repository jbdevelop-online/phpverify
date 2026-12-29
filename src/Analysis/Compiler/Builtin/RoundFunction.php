<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Builtin;

use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Semantics\FloatSemantics;
use PHPVerify\Analysis\Smt\PhpArraySmt;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Smt\SmtTerm;
use PHPVerify\Analysis\Type\FloatType;

/**
 * round() to a literal number of decimals, halves away from zero.
 *
 * To integers the result is exact, except very near a half, where PHP 8.3 rounds as if the number were one, and from
 * 10^15 on, where it does not round. To decimals PHP scales the number, whose digits then depend on the version. There
 * the result is left open: between the integers around the number while the scaled number has at most 14 digits before
 * the point, and otherwise only not on the other side of zero, since PHP 8.4 may leave that interval.
 */
final readonly class RoundFunction implements BuiltinFunctionInterface
{
    /** Bound for the relative distance from a half within which PHP 8.3 rounds as if it were one. */
    private const float NEAR = 1e-14;

    /** Magnitude from which PHP 8.3 returns the number as it is. */
    private const float UNROUNDED = 1e15;

    /** Digits before the point up to which scaling keeps integers exact. */
    private const int DIGITS = 14;

    /** @inheritDoc */
    public function name(): string
    {
        return 'round';
    }

    /** @inheritDoc */
    public function accepts(int $arguments): bool
    {
        return $arguments === 1 || $arguments === 2;
    }

    /** @inheritDoc */
    public function compile(array $arguments, ExpressionCompiler $compiler): ExpressionData
    {
        $decimals = isset($arguments[1]) ? SmtTerm::integerValue(FloatSemantics::integer($arguments[1])->term) : 0;
        if ($decimals === null || $decimals < 0) {
            throw new UnsupportedException('Unsupported call to round(): the number of decimals must be a literal that is not negative.');
        }
        $number = FloatSemantics::of($arguments[0]);
        if (!$arguments[0]->sort instanceof FloatType) {
            return $number;
        }
        $compiler->evaluation()->approximate();
        $compiler->heaps()->assume(PhpArraySmt::bind([$number->term], static fn (string $x): string => PhpArraySmt::bind(["(approx_round {$x} {$decimals})"], static fn (string $r): string => self::bounds($x, $r, $decimals))));
        $term = $decimals > 0 ? "(approx_round {$number->term} {$decimals})" : PhpArraySmt::bind([$number->term], static fn (string $x): string => SmtBuilder::select(
            SmtBuilder::or(self::isNearHalf($x), self::reaches($x, self::UNROUNDED)),
            "(approx_round {$x} 0)",
            SmtBuilder::apply('fp.roundToIntegral RNA', $x),
        ));

        return new ExpressionData(new FloatType(), $term, $number->safe);
    }

    /**
     * Builds what is known of a result left open.
     *
     * @param string $x Term of the number.
     * @param string $r Term of the result.
     * @param int $decimals Number of decimals.
     * @return string Boolean SMT term.
     */
    private static function bounds(string $x, string $r, int $decimals): string
    {
        $between = static fn (string $low, string $high): string => SmtBuilder::and(SmtBuilder::apply('fp.leq', $low, $r), SmtBuilder::apply('fp.leq', $r, $high));
        $around = $between(SmtBuilder::apply('fp.roundToIntegral RTN', $x), SmtBuilder::apply('fp.roundToIntegral RTP', $x));
        $zero = FloatSemantics::literal(0.0);
        $isIntegral = SmtBuilder::apply('fp.eq', $r, SmtBuilder::apply('fp.roundToIntegral RNE', $r));

        return SmtBuilder::select(SmtBuilder::apply('fp.isNaN', $x), SmtBuilder::apply('fp.isNaN', $r), $decimals === 0
            ? SmtBuilder::and($around, SmtBuilder::or($isIntegral, self::reaches($x, self::UNROUNDED)))
            : SmtBuilder::and(
                SmtBuilder::implies(SmtBuilder::apply('fp.leq', $zero, $x), SmtBuilder::apply('fp.leq', $zero, $r)),
                SmtBuilder::implies(SmtBuilder::apply('fp.leq', $x, $zero), SmtBuilder::apply('fp.leq', $r, $zero)),
                $decimals > self::DIGITS ? SmtBuilder::true() : SmtBuilder::or(self::reaches($x, 10.0 ** (self::DIGITS - $decimals)), $around),
            ));
    }

    /**
     * Builds the condition that a number has at least some magnitude.
     *
     * @param string $x Term of the number.
     * @param float $magnitude Magnitude.
     * @return string Boolean SMT term.
     */
    private static function reaches(string $x, float $magnitude): string
    {
        return FloatSemantics::operation('>=', SmtBuilder::apply('fp.abs', $x), FloatSemantics::literal($magnitude));
    }

    /**
     * Builds the condition that a float is not a half but so near to one that the versions of PHP may differ.
     *
     * @param string $x Float term.
     * @return string Boolean SMT term.
     */
    private static function isNearHalf(string $x): string
    {
        $fraction = SmtBuilder::apply('fp.abs', FloatSemantics::operation('-', $x, SmtBuilder::apply('fp.roundToIntegral RTZ', $x)));

        return PhpArraySmt::bind([SmtBuilder::apply('fp.abs', FloatSemantics::operation('-', $fraction, FloatSemantics::literal(0.5)))], static fn (string $distance): string => SmtBuilder::and(
            SmtBuilder::not(SmtBuilder::apply('fp.isZero', $distance)),
            FloatSemantics::operation('<=', $distance, FloatSemantics::operation('*', SmtBuilder::apply('fp.abs', $x), FloatSemantics::literal(self::NEAR))),
        ));
    }
}
