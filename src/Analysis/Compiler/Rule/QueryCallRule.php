<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Rule;

use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PHPVerify\Analysis\Compiler\EvaluationOrderInterface;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Compiler\ExpressionRuleInterface;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Exception\UnsupportedException;

/**
 * Compiles calls of query methods in contracts (`$object->method(...)`) to the values their contracts define.
 *
 * Only contracts use it: a call in program code is an effect applied through the call resolver.
 */
class QueryCallRule implements ExpressionRuleInterface, EvaluationOrderInterface
{
    /**
     * Accepts instance method calls with a literal name.
     *
     * @param Expr $node PHP expression node.
     * @return bool True for `$object->method(...)`, but not for first-class callables.
     */
    public function supports(Expr $node): bool
    {
        return $node instanceof Expr\MethodCall && $node->name instanceof Identifier && !$node->isFirstClassCallable();
    }

    /**
     * Lists the receiver and the arguments, which PHP evaluates before the call.
     *
     * @param Expr $node Query.
     * @return list<Expr> Operand expressions.
     */
    public function evaluationOrder(Expr $node): array
    {
        return CallResultRule::arguments($node);
    }

    /**
     * Replaces the call by the value its method returns in the current object state.
     *
     * @param Expr $node Query.
     * @param array<string, ExpressionData> $variables Variables visible to the contract.
     * @param ExpressionCompiler $compiler Compiler providing the queries.
     * @return ExpressionData Exact value.
     * @throws UnsupportedException When the method is not a supported query.
     */
    public function compile(Expr $node, array $variables, ExpressionCompiler $compiler): ExpressionData
    {
        assert($node instanceof Expr\MethodCall);

        return $compiler->queries()->expand($node, $compiler->compileOperands(CallResultRule::arguments($node), $variables), $compiler);
    }
}
