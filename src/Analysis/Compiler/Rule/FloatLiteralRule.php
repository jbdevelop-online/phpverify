<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Rule;

use PhpParser\Node\Expr;
use PhpParser\Node\Scalar\Float_;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Compiler\ExpressionRuleInterface;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Semantics\FloatSemantics;
use PHPVerify\Analysis\Type\FloatType;

/**
 * Compiles float literals to the doubles PHP's parser gives.
 */
class FloatLiteralRule implements ExpressionRuleInterface
{
    /**
     * Accepts float literals.
     *
     * @param Expr $node PHP expression node.
     * @return bool True for a float literal.
     */
    public function supports(Expr $node): bool
    {
        return $node instanceof Float_;
    }

    /**
     * Compiles the literal.
     *
     * @param Expr $node Float literal.
     * @param array<string, ExpressionData> $variables Unused variable scope.
     * @param ExpressionCompiler $compiler Unused compiler.
     * @return ExpressionData Float constant.
     */
    public function compile(Expr $node, array $variables, ExpressionCompiler $compiler): ExpressionData
    {
        assert($node instanceof Float_);

        return new ExpressionData(new FloatType(), FloatSemantics::literal($node->value));
    }
}
