<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Rule;

use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Compiler\ExpressionRuleInterface;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Semantics\FloatSemantics;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\ByteStringType;
use PHPVerify\Analysis\Type\FloatType;

/**
 * Compiles constants of PHP whose value is the same on every supported platform.
 */
class PhpConstantRule implements ExpressionRuleInterface
{
    /**
     * Maps constant names, whose case matters, to values.
     *
     * @return array<string, int|float|string> Value by name.
     */
    protected function constants(): array
    {
        return [
            'PHP_INT_MAX' => PHP_INT_MAX,
            'PHP_INT_MIN' => PHP_INT_MIN,
            'PHP_INT_SIZE' => 8,
            'PHP_FLOAT_MAX' => PHP_FLOAT_MAX,
            'PHP_FLOAT_MIN' => PHP_FLOAT_MIN,
            'PHP_FLOAT_EPSILON' => PHP_FLOAT_EPSILON,
            'INF' => INF,
            'NAN' => NAN,
            'M_PI' => M_PI,
        ];
    }

    /**
     * Accepts these constants.
     *
     * @param Expr $node PHP expression node.
     * @return bool True for a mapped name.
     */
    public function supports(Expr $node): bool
    {
        return $node instanceof Expr\ConstFetch && isset($this->constants()[$node->name->getLast()]) && count($node->name->getParts()) === 1;
    }

    /**
     * Compiles the constant to its value.
     *
     * @param Expr $node Constant fetch node.
     * @param array<string, ExpressionData> $variables Unused variable scope.
     * @param ExpressionCompiler $compiler Unused compiler.
     * @return ExpressionData Constant.
     * @throws UnsupportedException When the name may be that of a constant in the current namespace.
     */
    public function compile(Expr $node, array $variables, ExpressionCompiler $compiler): ExpressionData
    {
        assert($node instanceof Expr\ConstFetch);
        $value = $this->constants()[$node->name->getLast()];
        if (!$node->name instanceof Name\FullyQualified && $node->name->hasAttribute('namespacedName')) {
            throw new UnsupportedException("Unsupported constant {$node->name->toString()}: the current namespace may declare it. Write \\{$node->name->toString()}.");
        }

        return match (true) {
            is_int($value) => new ExpressionData(SortEnum::Int, SmtBuilder::integer($value)),
            is_float($value) => new ExpressionData(new FloatType(), FloatSemantics::literal($value)),
            default => new ExpressionData(new ByteStringType(), SmtBuilder::string($value)),
        };
    }
}
