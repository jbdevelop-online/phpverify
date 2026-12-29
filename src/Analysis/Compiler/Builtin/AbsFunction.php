<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Builtin;

use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Semantics\Numbers;
use PHPVerify\Analysis\Smt\SmtBuilder;

/**
 * abs() of a number; abs(PHP_INT_MIN) is a float in PHP, so an unrepresentable result is unsafe.
 */
final class AbsFunction implements BuiltinFunctionInterface
{
    /** @inheritDoc */
    public function name(): string
    {
        return 'abs';
    }

    /** @inheritDoc */
    public function accepts(int $arguments): bool
    {
        return $arguments === 1;
    }

    /** @inheritDoc */
    public function compile(array $arguments, ExpressionCompiler $compiler): ExpressionData
    {
        return Numbers::single(
            $arguments[0],
            static fn (ExpressionData $value): ExpressionData => $compiler->integers()->arithmetic(SmtBuilder::apply('ite', SmtBuilder::apply('>=', $value->term, '0'), $value->term, SmtBuilder::apply('-', $value->term)), $value->safe),
            static fn (ExpressionData $value): ExpressionData => new ExpressionData($value->sort, SmtBuilder::apply('fp.abs', $value->term), $value->safe),
        );
    }
}
