<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Rule;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Cast;
use PHPVerify\Analysis\Compiler\EvaluationOrderInterface;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Compiler\ExpressionRuleInterface;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Semantics\Conversion;

/**
 * Compiles casts to int, float, string, bool and array.
 */
class CastRule implements ExpressionRuleInterface, EvaluationOrderInterface
{
    /**
     * Accepts casts.
     *
     * @param Expr $node PHP expression node.
     * @return bool True for a cast to a modelled type.
     */
    public function supports(Expr $node): bool
    {
        return $node instanceof Cast\Int_ || $node instanceof Cast\Double || $node instanceof Cast\String_ || $node instanceof Cast\Bool_ || $node instanceof Cast\Array_;
    }

    /**
     * Lists the operand.
     *
     * @param Expr $node Cast.
     * @return list<Expr> Operand.
     */
    public function evaluationOrder(Expr $node): array
    {
        return $node instanceof Cast ? [$node->expr] : [];
    }

    /**
     * Converts the operand.
     *
     * @param Expr $node Cast.
     * @param array<string, ExpressionData> $variables Variable scope for the operand.
     * @param ExpressionCompiler $compiler Compiler for the operand.
     * @return ExpressionData Value of the target type.
     * @throws UnsupportedException When the conversion is not modelled.
     */
    public function compile(Expr $node, array $variables, ExpressionCompiler $compiler): ExpressionData
    {
        assert($node instanceof Cast);
        $value = $compiler->compile($node->expr, $variables);
        $conversion = new Conversion($compiler->evaluation());

        return match (true) {
            $node instanceof Cast\Int_ => $conversion->toInt($value),
            $node instanceof Cast\Double => $conversion->toFloat($value),
            $node instanceof Cast\String_ => $conversion->toString($value),
            $node instanceof Cast\Bool_ => $value->asCondition(),
            $node instanceof Cast\Array_ => $conversion->toArray($value),
            default => throw new UnsupportedException('Unsupported expression: ' . $node->getType()),
        };
    }
}
