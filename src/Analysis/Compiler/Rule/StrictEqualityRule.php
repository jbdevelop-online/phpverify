<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Rule;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PHPVerify\Analysis\Compiler\EvaluationOrderInterface;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Compiler\ExpressionRuleInterface;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\ValueIdentity;

/**
 * Compiles === and !== as ValueIdentity defines them.
 */
class StrictEqualityRule implements ExpressionRuleInterface, EvaluationOrderInterface
{
    /**
     * Accepts identity and non-identity nodes.
     *
     * @param Expr $node PHP expression node.
     * @return bool True for === and !==.
     */
    public function supports(Expr $node): bool
    {
        return $node instanceof BinaryOp\Identical || $node instanceof BinaryOp\NotIdentical;
    }

    /**
     * Lists both operands, left first.
     *
     * @param Expr $node Identity node.
     * @return list<Expr> Operands in evaluation order.
     */
    public function evaluationOrder(Expr $node): array
    {
        return [$node->left, $node->right];
    }

    /**
     * Compares the operands for equality, negating for !==.
     *
     * @param Expr $node Identity node.
     * @param array<string, ExpressionData> $variables Variable scope for the operands.
     * @param ExpressionCompiler $compiler Compiler for the operands.
     * @return ExpressionData Boolean result.
     * @throws UnsupportedException When the identity of the operands is not modelled.
     */
    public function compile(Expr $node, array $variables, ExpressionCompiler $compiler): ExpressionData
    {
        $left = $compiler->compile($node->left, $variables);
        $right = $compiler->compile($node->right, $variables);
        $equal = ValueIdentity::of($left, $right);

        return new ExpressionData(
            SortEnum::Bool,
            $node instanceof BinaryOp\NotIdentical ? SmtBuilder::not($equal) : $equal,
            SmtBuilder::and($left->safe, $right->safe),
        );
    }
}
