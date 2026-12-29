<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Rule;

use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPVerify\Analysis\Compiler\EvaluationOrderInterface;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Compiler\ExpressionRuleInterface;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Type\ArrayType;
use PHPVerify\Analysis\Type\OffsetReadableInterface;

/**
 * Compiles `$value[$offset]` reads by delegating to the container's type; a read is safe only where the offset exists.
 */
class OffsetReadRule implements ExpressionRuleInterface, EvaluationOrderInterface
{
    /**
     * Accepts offset reads with an offset; `$value[]` only appears as an assignment target.
     *
     * @param Expr $node PHP expression node.
     * @return bool True for offset reads.
     */
    public function supports(Expr $node): bool
    {
        return $node instanceof Expr\ArrayDimFetch && $node->dim !== null;
    }

    /**
     * Lists the container and then the offset, as PHP evaluates them.
     *
     * @param Expr $node Offset read node.
     * @return list<Expr> Container and offset.
     */
    public function evaluationOrder(Expr $node): array
    {
        return [$node->var, $node->dim];
    }

    /**
     * Reads the offset through the container type's semantics.
     *
     * @param Expr $node Offset read node.
     * @param array<string, ExpressionData> $variables Variable scope for the operands.
     * @param ExpressionCompiler $compiler Compiler for the operands.
     * @return ExpressionData Element value.
     * @throws UnsupportedException When the container's type has no offset semantics.
     */
    public function compile(Expr $node, array $variables, ExpressionCompiler $compiler): ExpressionData
    {
        $element = $this->constantElement($node, $variables, $compiler);
        if ($element !== null) {
            return $compiler->compile($element, []);
        }
        [$container, $offset] = $compiler->compileOperands([$node->var, $node->dim], $variables);
        $type = $container->sort;

        return $type instanceof OffsetReadableInterface
            ? $type->offsetValue($container, $offset)->withSafety($type->offsetExists($container, $offset))
            : throw new UnsupportedException("Unsupported offset read of {$type->name()}.");
    }

    /**
     * Finds the element a literal key has in a constant array, so that one element of a large table does not take the whole table.
     *
     * @param Expr $node Offset read node.
     * @param array<string, ExpressionData> $variables Variable scope for the key.
     * @param ExpressionCompiler $compiler Compiler knowing the constants of the source.
     * @return Expr|null Literal or enum case, which PHP evaluates without error; null when the array or the key is no such constant, or the key does not exist.
     * @throws UnsupportedException When the constant has no certain value or the key is not supported.
     */
    private function constantElement(Expr $node, array $variables, ExpressionCompiler $compiler): ?Expr
    {
        $array = match (true) {
            $node->var instanceof Expr\ClassConstFetch && $node->var->class instanceof Name && $node->var->name instanceof Identifier
                && $compiler->names()->enum($node->var->class)?->case($node->var->name->toString()) === null => $compiler->names()->constant($node->var, $compiler->restrictsConstants()),
            $node->var instanceof Expr\ArrayDimFetch && $node->var->dim !== null => $this->constantElement($node->var, $variables, $compiler),
            default => null,
        };
        $key = $array instanceof Expr\Array_ ? ArrayType::literalOf($compiler->compile($node->dim, $variables)) : null;
        if ($key === null) {
            return null;
        }
        $elements = [];
        foreach ($array->items as $item) {
            $itemKey = $item->key === null ? null : ArrayType::literalOf($compiler->compile($item->key, []));
            $itemKey === null ? $elements[] = $item->value : $elements[$itemKey] = $item->value;
        }

        return $elements[$key] ?? null;
    }
}
