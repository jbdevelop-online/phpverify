<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Builtin;

use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Semantics\FloatSemantics;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\FloatType;

/**
 * floor(), ceil() and sqrt(), which return floats also for ints.
 */
final readonly class RoundingFunction implements BuiltinFunctionInterface
{
    /**
     * @param string $name Function name.
     * @param string $operation SMT operation with its rounding mode.
     */
    public function __construct(private string $name, private string $operation) {}

    /**
     * Creates the supported functions.
     *
     * @return list<self> Functions.
     */
    public static function defaults(): array
    {
        return [new self('floor', 'fp.roundToIntegral RTN'), new self('ceil', 'fp.roundToIntegral RTP'), new self('sqrt', 'fp.sqrt RNE')];
    }

    /** @inheritDoc */
    public function name(): string
    {
        return $this->name;
    }

    /** @inheritDoc */
    public function accepts(int $arguments): bool
    {
        return $arguments === 1;
    }

    /** @inheritDoc */
    public function compile(array $arguments, ExpressionCompiler $compiler): ExpressionData
    {
        $value = FloatSemantics::of($arguments[0]);

        return new ExpressionData(new FloatType(), SmtBuilder::apply($this->operation, $value->term), $value->safe);
    }
}
