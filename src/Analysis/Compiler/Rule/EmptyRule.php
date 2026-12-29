<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Rule;

use PhpParser\Node\Expr;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Smt\SmtBuilder;

/**
 * Compiles empty() of a local variable or an element: true when it does not exist or its value is falsy.
 */
class EmptyRule extends AbstractPresenceRule
{
    /**
     * Accepts empty() constructs.
     *
     * @param Expr $node PHP expression node.
     * @return bool True for empty().
     */
    public function supports(Expr $node): bool
    {
        return $node instanceof Expr\Empty_;
    }

    /**
     * Tests the variable's existence and falsiness.
     *
     * @param Expr $node empty() node.
     * @param array<string, ExpressionData> $variables Variable scope of the compilation.
     * @param ExpressionCompiler $compiler Compiler providing what the state establishes.
     * @return ExpressionData Boolean result.
     */
    public function compile(Expr $node, array $variables, ExpressionCompiler $compiler): ExpressionData
    {
        $tested = $this->presence($node->expr, $variables, $compiler);
        $condition = $tested->value?->asCondition();

        return new ExpressionData(
            SortEnum::Bool,
            $condition === null ? SmtBuilder::true() : SmtBuilder::or(SmtBuilder::not($tested->exists), SmtBuilder::not($condition->term)),
            $condition === null ? $tested->safe : SmtBuilder::and($tested->safe, SmtBuilder::implies($tested->exists, $condition->safe)),
        );
    }
}
