<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Rule;

use PhpParser\Node\Expr;
use PHPVerify\Analysis\Compiler\EvaluationOrderInterface;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Compiler\ExpressionRuleInterface;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Semantics\Numbers;
use PHPVerify\Analysis\Smt\SmtBuilder;

/**
 * Compiles `<=>` of numbers.
 */
class SpaceshipRule implements ExpressionRuleInterface, EvaluationOrderInterface
{
    /**
     * Accepts the combined comparison.
     *
     * @param Expr $node PHP expression node.
     * @return bool True for `<=>`.
     */
    public function supports(Expr $node): bool
    {
        return $node instanceof Expr\BinaryOp\Spaceship;
    }

    /**
     * Lists both operands, left first.
     *
     * @param Expr $node Comparison node.
     * @return list<Expr> Operands in evaluation order.
     */
    public function evaluationOrder(Expr $node): array
    {
        return $node instanceof Expr\BinaryOp ? [$node->left, $node->right] : [];
    }

    /**
     * Compares the operands; PHP gives 1 when one is NAN.
     *
     * @param Expr $node Comparison node.
     * @param array<string, ExpressionData> $variables Variable scope for the operands.
     * @param ExpressionCompiler $compiler Compiler for the operands.
     * @return ExpressionData -1, 0 or 1.
     */
    public function compile(Expr $node, array $variables, ExpressionCompiler $compiler): ExpressionData
    {
        assert($node instanceof Expr\BinaryOp);
        [$left, $right] = $compiler->compileOperands([$node->left, $node->right], $variables);
        $less = Numbers::compared('<', $left, $right);
        $notGreater = Numbers::compared('<=', $left, $right);

        return new ExpressionData(SortEnum::Int, SmtBuilder::select($less->term, SmtBuilder::integer(-1), SmtBuilder::select($notGreater->term, '0', '1')), $less->safe);
    }
}
