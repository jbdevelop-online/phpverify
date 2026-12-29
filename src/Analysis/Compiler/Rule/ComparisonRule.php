<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Rule;

use PhpParser\Node\Expr\BinaryOp;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Semantics\Numbers;

/**
 * Compiles ordering comparisons of numbers.
 */
class ComparisonRule extends AbstractNumericBinaryRule
{
    /**
     * Maps comparison operator nodes to PHP operators.
     *
     * @return array<class-string<BinaryOp>, string> Node class mapped to its operator.
     */
    protected function operators(): array
    {
        return [
            BinaryOp\Smaller::class => '<',
            BinaryOp\SmallerOrEqual::class => '<=',
            BinaryOp\Greater::class => '>',
            BinaryOp\GreaterOrEqual::class => '>=',
        ];
    }

    /**
     * Compares the numbers.
     *
     * @param string $operator PHP operator.
     * @param ExpressionData $left Left operand.
     * @param ExpressionData $right Right operand.
     * @param ExpressionCompiler $compiler Compiler providing integer semantics.
     * @return ExpressionData Result.
     */
    protected function result(string $operator, ExpressionData $left, ExpressionData $right, ExpressionCompiler $compiler): ExpressionData
    {
        return Numbers::compared($operator, $left, $right);
    }
}
