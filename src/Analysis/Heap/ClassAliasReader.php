<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Heap;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;
use PHPVerify\Analysis\Data\ClassAliasData;

/**
 * Finds where code may give a class another name, and which class.
 */
final class ClassAliasReader
{
    /**
     * Lists the aliases code may make: calls of class_alias() and mentions of it by a string, which may be a callback.
     *
     * @param list<Node> $nodes Name-resolved nodes.
     * @return list<ClassAliasData> Aliases.
     */
    public function in(array $nodes): array
    {
        $finder = new NodeFinder();
        $aliases = $finder->find($nodes, fn (Node $node): bool => $this->read($node) !== null);
        if (array_filter($aliases, static fn (Node $node): bool => $node instanceof Node\Scalar\String_) !== []) {
            $compared = $this->compared($nodes);
            $aliases = array_filter($aliases, static fn (Node $node): bool => !isset($compared[spl_object_id($node)]));
        }

        return array_values(array_filter(array_map($this->read(...), $aliases)));
    }

    /**
     * Reads the alias one node may make.
     *
     * @param Node $node Any name-resolved node; its descendants are not read.
     * @return ClassAliasData|null Alias, or null for other nodes.
     */
    public function read(Node $node): ?ClassAliasData
    {
        return match (true) {
            $node instanceof Expr\FuncCall => InvocationReader::functionName($node) === 'class_alias' ? new ClassAliasData($node->isFirstClassCallable() ? null : $this->aliased($node->getArgs())) : null,
            $node instanceof Node\Scalar\String_ => strtolower(ltrim($node->value, '\\')) === 'class_alias' ? new ClassAliasData(null) : null,
            default => null,
        };
    }

    /**
     * Returns the class that gets another name.
     *
     * @param array<Node\Arg> $arguments Arguments of class_alias().
     * @return string|null Lower-case fully qualified name, or null when it is computed.
     */
    private function aliased(array $arguments): ?string
    {
        foreach ($arguments as $position => $argument) {
            if ($argument->unpack) {
                return null;
            }
            if ($argument->name === null ? $position === 0 : $argument->name->toString() === 'class') {
                return LiteralClassName::of($argument->value);
            }
        }

        return null;
    }

    /**
     * Lists the strings that are only keys of arrays or compared, and so call nothing.
     *
     * @param list<Node> $nodes Nodes.
     * @return array<int, true> Object ids as keys.
     */
    private function compared(array $nodes): array
    {
        $compared = [];
        foreach ((new NodeFinder())->find($nodes, static fn (Node $node): bool => $node instanceof Node\ArrayItem || $node instanceof Expr\BinaryOp\Identical || $node instanceof Expr\BinaryOp\NotIdentical || $node instanceof Expr\BinaryOp\Equal || $node instanceof Expr\BinaryOp\NotEqual) as $node) {
            foreach ($node instanceof Node\ArrayItem ? [$node->key] : [$node->left, $node->right] as $value) {
                if ($value !== null) {
                    $compared[spl_object_id($value)] = true;
                }
            }
        }

        return $compared;
    }
}
