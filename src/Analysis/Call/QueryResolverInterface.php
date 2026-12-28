<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Call;

use PhpParser\Node\Expr;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Exception\UnsupportedException;

/**
 * Replaces calls of query methods in contracts by the values the methods certainly return.
 */
interface QueryResolverInterface
{
    /**
     * Returns the value of a query in the object state the compiler currently reads.
     *
     * @param Expr\MethodCall $call Instance method call with a literal name.
     * @param list<ExpressionData> $operands Receiver, then the arguments.
     * @param ExpressionCompiler $compiler Contract compiler, whose heap services hold the object state.
     * @return ExpressionData Exact value, safe only where the call is permitted and returns it.
     * @throws UnsupportedException When the method is not a supported query.
     */
    public function query(Expr\MethodCall $call, array $operands, ExpressionCompiler $compiler): ExpressionData;
}
