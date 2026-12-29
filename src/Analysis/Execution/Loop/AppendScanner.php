<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution\Loop;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Finds the arrays code changes only by appending to them, as `$rows[] = $row` does.
 */
final readonly class AppendScanner
{
    /**
     * Tells whether every write to a variable appends an element.
     *
     * @param Node $code Code to search, of which the engine supports every effect.
     * @param string $name Variable name without the dollar sign.
     * @return bool False when it is also written otherwise.
     */
    public static function onlyAppends(Node $code, string $name): bool
    {
        return (new NodeFinder())->findFirst([$code], static fn (Node $node): bool => array_filter(self::targets($node), static fn (Node $target): bool => !self::isAppend($node, $target, $name) && self::writes($target, $name)) !== []) === null;
    }

    /**
     * Lists what a node itself writes to or takes a reference of.
     *
     * @param Node $node Node.
     * @return list<Node> Targets.
     */
    private static function targets(Node $node): array
    {
        return array_values(array_filter(match (true) {
            $node instanceof Expr\AssignRef => [$node->var, $node->expr],
            $node instanceof Expr\Assign, $node instanceof Expr\AssignOp,
            $node instanceof Expr\PreInc, $node instanceof Expr\PostInc, $node instanceof Expr\PreDec, $node instanceof Expr\PostDec,
            $node instanceof Stmt\Catch_, $node instanceof Node\StaticVar => [$node->var],
            $node instanceof Stmt\Unset_, $node instanceof Stmt\Global_ => $node->vars,
            $node instanceof Stmt\Foreach_ => [$node->keyVar, $node->valueVar, $node->byRef ? $node->expr : null],
            $node instanceof Node\ClosureUse && $node->byRef => [$node->var],
            $node instanceof Node\ArrayItem && $node->byRef => [$node->value],
            default => [],
        }));
    }

    /**
     * Tells whether a write appends to a variable.
     *
     * @param Node $node Writing node.
     * @param Node $target What it writes to.
     * @param string $name Variable name without the dollar sign.
     * @return bool True for `$name[] = ...`.
     */
    private static function isAppend(Node $node, Node $target, string $name): bool
    {
        return $node instanceof Expr\Assign && $target instanceof Expr\ArrayDimFetch && $target->dim === null
            && $target->var instanceof Expr\Variable && $target->var->name === $name;
    }

    /**
     * Tells whether writing to a target may change a variable.
     *
     * @param Node $target Written expression, of which list() may have several.
     * @param string $name Variable name without the dollar sign.
     * @return bool True for the variable, its elements and variables named at run time.
     */
    private static function writes(Node $target, string $name): bool
    {
        if ($target instanceof Expr\List_ || $target instanceof Expr\Array_) {
            return array_filter($target->items, static fn (?Node\ArrayItem $item): bool => $item !== null && self::writes($item->value, $name)) !== [];
        }
        while ($target instanceof Expr\ArrayDimFetch) {
            $target = $target->var;
        }

        return $target instanceof Expr\Variable && (!is_string($target->name) || $target->name === $name);
    }
}
