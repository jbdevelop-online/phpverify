<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Rule;

use PhpParser\Node\Expr;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Expr\BinaryOp;
use PHPVerify\Analysis\Compiler\EvaluationOrderInterface;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Compiler\ExpressionRuleInterface;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\ByteStringType;

/**
 * Compiles `.`: both operands converted to strings by their types, then joined.
 */
class ConcatRule implements ExpressionRuleInterface, EvaluationOrderInterface
{
    /**
     * Accepts concatenations.
     *
     * @param Expr $node PHP expression node.
     * @return bool True for `.` and strings such as `"n: $n"`.
     */
    public function supports(Expr $node): bool
    {
        return $node instanceof BinaryOp\Concat || $node instanceof InterpolatedString;
    }

    /**
     * Lists the operands, which PHP always evaluates left to right.
     *
     * @param Expr $node Concatenation node.
     * @return list<Expr> Operands.
     */
    public function evaluationOrder(Expr $node): array
    {
        return $node instanceof InterpolatedString
            ? array_values(array_filter($node->parts, static fn (Expr|InterpolatedStringPart $part): bool => $part instanceof Expr))
            : [$node->left, $node->right];
    }

    /**
     * Joins the string conversions of the operands.
     *
     * @param Expr $node Concatenation node.
     * @param array<string, ExpressionData> $variables Variable scope for the operands.
     * @param ExpressionCompiler $compiler Compiler for the operands.
     * @return ExpressionData String result.
     */
    public function compile(Expr $node, array $variables, ExpressionCompiler $compiler): ExpressionData
    {
        $parts = $node instanceof InterpolatedString
            ? array_map(static fn (Expr|InterpolatedStringPart $part): Expr => $part instanceof Expr ? $part : new String_($part->value), $node->parts)
            : [$node->left, $node->right];
        $operands = $compiler->compileOperands($parts, $variables);
        $strings = array_map(static fn (ExpressionData $operand): string => $operand->sort->stringValue($operand->term), $operands);

        return new ExpressionData(
            new ByteStringType(),
            count($strings) === 1 ? $strings[0] : SmtBuilder::apply('str.++', ...$strings),
            SmtBuilder::and(...array_map(static fn (ExpressionData $operand): string => $operand->safe, $operands)),
        );
    }
}
