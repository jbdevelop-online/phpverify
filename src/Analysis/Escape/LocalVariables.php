<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Escape;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;

/**
 * Tells which local variables code uses where it does not write them as variables.
 */
final class LocalVariables
{
    /** Functions using local variables or arguments that the call does not name. */
    private const array UNNAMED = ['extract', 'get_defined_vars', 'func_get_args', 'func_get_arg', 'parse_str'];

    /**
     * Finds code that may use local variables without naming them.
     *
     * @param list<Node> $nodes Code.
     * @return Node|null First such node, or null.
     */
    public static function hiddenAccess(array $nodes): ?Node
    {
        return (new NodeFinder())->findFirst($nodes, static fn (Node $node): bool => ($node instanceof Expr\Variable && !is_string($node->name)) || $node instanceof Expr\Include_ || $node instanceof Expr\Eval_
            || TraceFlow::calls($node, self::UNNAMED) || self::compacted($node) === null);
    }

    /**
     * Lists the elements of the array that compact() makes, which is the same as one written with these variables.
     *
     * @param Node $node Any node.
     * @return list<Node\ArrayItem>|null Elements, or null when the call computes a name. None for all other nodes.
     */
    public static function compacted(Node $node): ?array
    {
        if (!$node instanceof Expr\FuncCall || !TraceFlow::calls($node, ['compact'])) {
            return [];
        }
        $names = $node->isFirstClassCallable() ? null : self::texts($node->getArgs());

        return $names === null ? null : array_map(static fn (string $name): Node\ArrayItem => new Node\ArrayItem(new Expr\Variable($name), new Node\Scalar\String_($name)), $names);
    }

    /**
     * Lists literal texts, also those in literal arrays, whose elements compact() reads like arguments.
     *
     * @param array<Node\Arg|Node\ArrayItem|null> $values Arguments or elements.
     * @return list<string>|null Texts, or null when one is computed.
     */
    private static function texts(array $values): ?array
    {
        $texts = [];
        foreach ($values as $value) {
            $found = match (true) {
                $value?->value instanceof Node\Scalar\String_ => [$value->value->value],
                $value?->value instanceof Expr\Array_ => self::texts($value->value->items),
                default => null,
            };
            if ($found === null) {
                return null;
            }
            array_push($texts, ...$found);
        }

        return $texts;
    }
}
