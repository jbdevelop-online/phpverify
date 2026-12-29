<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Rule;

use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Compiler\ExpressionRuleInterface;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Exception\UnsupportedException;

/**
 * Compiles class constants whose value is certain, enum cases such as `Suit::Hearts` included; `Suit::class` is not supported.
 */
class ClassConstantRule implements ExpressionRuleInterface
{
    /**
     * Accepts constants of a named class.
     *
     * @param Expr $node PHP expression node.
     * @return bool True for `Name::Constant`.
     */
    public function supports(Expr $node): bool
    {
        return $node instanceof Expr\ClassConstFetch && $node->class instanceof Name && $node->name instanceof Identifier;
    }

    /**
     * Returns the named case or the value of the constant.
     *
     * @param Expr $node Class constant node.
     * @param array<string, ExpressionData> $variables Unused variable scope.
     * @param ExpressionCompiler $compiler Compiler knowing the enums and constants of the source.
     * @return ExpressionData Value.
     * @throws UnsupportedException When the name does not certainly denote an enum case or a constant of the source with a certain value.
     */
    public function compile(Expr $node, array $variables, ExpressionCompiler $compiler): ExpressionData
    {
        assert($node instanceof Expr\ClassConstFetch && $node->class instanceof Name && $node->name instanceof Identifier);
        $case = $compiler->names()->enum($node->class)?->case($node->name->toString());
        if ($case !== null) {
            return $case;
        }
        $value = $compiler->names()->constant($node, $compiler->restrictsConstants());

        return $value !== null ? $compiler->compile($value, []) : throw new UnsupportedException(
            "Unsupported expression: Expr_ClassConstFetch. {$node->class->toString()}::{$node->name->toString()} is not certainly a case or constant declared in the analysed source"
            . ($node->class instanceof Name\FullyQualified ? '.' : '; contracts must write the fully qualified name, such as \App\Suit::Hearts.'),
        );
    }
}
