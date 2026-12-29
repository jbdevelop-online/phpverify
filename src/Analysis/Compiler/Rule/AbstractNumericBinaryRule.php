<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Rule;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PHPVerify\Analysis\Compiler\EvaluationOrderInterface;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Compiler\ExpressionRuleInterface;
use PHPVerify\Analysis\Data\ExpressionData;

/**
 * Shared compilation of binary operators over two numbers.
 */
abstract class AbstractNumericBinaryRule implements ExpressionRuleInterface, EvaluationOrderInterface
{
    /**
     * Maps supported PHP operator node classes to PHP operators.
     *
     * @return array<class-string<BinaryOp>, string> Node class mapped to its operator.
     */
    abstract protected function operators(): array;

    /**
     * Applies an operator to compiled operands.
     *
     * @param string $operator PHP operator.
     * @param ExpressionData $left Left operand.
     * @param ExpressionData $right Right operand.
     * @param ExpressionCompiler $compiler Compiler providing integer semantics.
     * @return ExpressionData Result, whose safety includes that of the operands.
     */
    abstract protected function result(string $operator, ExpressionData $left, ExpressionData $right, ExpressionCompiler $compiler): ExpressionData;

    /**
     * Accepts binary operators listed in operators().
     *
     * @param Expr $node PHP expression node.
     * @return bool True for mapped operators.
     */
    public function supports(Expr $node): bool
    {
        return $node instanceof BinaryOp && isset($this->operators()[$node::class]);
    }

    /**
     * Lists both operands, left first.
     *
     * @param Expr $node Binary operator node.
     * @return list<Expr> Operands in evaluation order.
     */
    public function evaluationOrder(Expr $node): array
    {
        return [$node->left, $node->right];
    }

    /**
     * Compiles both operands and applies the mapped operator.
     *
     * @param Expr $node Binary operator node.
     * @param array<string, ExpressionData> $variables Variable scope for the operands.
     * @param ExpressionCompiler $compiler Compiler for the operands.
     * @return ExpressionData Result expression.
     */
    public function compile(Expr $node, array $variables, ExpressionCompiler $compiler): ExpressionData
    {
        [$left, $right] = $compiler->compileOperands([$node->left, $node->right], $variables);

        return $this->result($this->operators()[$node::class], $left, $right, $compiler);
    }
}
