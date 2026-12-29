<?php

declare(strict_types=1);

namespace PHPVerify\Verification;

use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Execution\SymbolicSizeBudget;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Contract\ContractReader;
use PHPVerify\Contract\Data\ContractExpressionData;

/**
 * Compiles the expressions of contracts together with the conditions under which they are defined.
 */
final readonly class ContractClauses
{
    /**
     * @param ExpressionCompiler $compiler Contract compiler.
     * @param ContractReader $contracts Parses the expressions.
     * @param SymbolicSizeBudget $size Budget charged for every compiled expression.
     */
    public function __construct(private ExpressionCompiler $compiler, private ContractReader $contracts, private SymbolicSizeBudget $size) {}

    /**
     * Compiles one expression of any type.
     *
     * @param ContractExpressionData $expression Expression.
     * @param array<string, ExpressionData> $scope Variables visible to the expression.
     * @return ExpressionData Compiled expression.
     * @throws UnsupportedException When the expression is unsupported.
     */
    public function expression(ContractExpressionData $expression, array $scope): ExpressionData
    {
        $compiled = $this->compiler->compileSideEffectFree($this->contracts->parse($expression), $scope);
        $this->size->reserve($compiled->term, $compiled->safe);

        return $compiled;
    }

    /**
     * Compiles Boolean expressions one by one.
     *
     * @param list<ContractExpressionData> $expressions Contract expressions.
     * @param array<string, ExpressionData> $scope Variables visible to the contracts.
     * @return list<ExpressionData> Boolean expressions in the same order.
     * @throws UnsupportedException When an expression is unsupported or not Boolean.
     */
    public function each(array $expressions, array $scope): array
    {
        return array_map(fn (ContractExpressionData $expression): ExpressionData => $this->expression($expression, $scope)->requireSort(SortEnum::Bool), $expressions);
    }

    /**
     * Compiles Boolean expressions into one conjunction.
     *
     * @param list<ContractExpressionData> $expressions Contract expressions.
     * @param array<string, ExpressionData> $scope Variables visible to the contracts.
     * @return ExpressionData Conjunction that is safe only when every expression is safe.
     * @throws UnsupportedException When an expression is unsupported or not Boolean.
     */
    public function all(array $expressions, array $scope): ExpressionData
    {
        return self::conjunction($this->each($expressions, $scope));
    }

    /**
     * Combines Boolean expressions into one, keeping every safety condition.
     *
     * @param list<ExpressionData> $expressions Boolean expressions.
     * @return ExpressionData Conjunction that is safe only when every operand is safe.
     */
    public static function conjunction(array $expressions): ExpressionData
    {
        return new ExpressionData(
            SortEnum::Bool,
            SmtBuilder::and(...array_map(static fn (ExpressionData $expression): string => $expression->term, $expressions)),
            SmtBuilder::and(...array_map(static fn (ExpressionData $expression): string => $expression->safe, $expressions)),
        );
    }
}
