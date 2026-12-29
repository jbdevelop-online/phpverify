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
     * Lists the aliases code may make: calls of class_alias() and strings with its name, which may be callbacks.
     *
     * @param list<Node> $nodes Name-resolved nodes.
     * @return list<ClassAliasData> Aliases.
     */
    public function in(array $nodes): array
    {
        return array_values(array_filter(array_map($this->read(...), (new NodeFinder())->findInstanceOf($nodes, Expr::class))));
    }

    /**
     * Reads the alias one node may make.
     *
     * @param Node $node Any name-resolved node; its descendants are not read.
     * @return ClassAliasData|null Alias, or null for other nodes.
     */
    public function read(Node $node): ?ClassAliasData
    {
        if ($node instanceof Node\Scalar\String_) {
            return strtolower(ltrim($node->value, '\\')) === 'class_alias' ? new ClassAliasData(null) : null;
        }
        if (!$node instanceof Expr\FuncCall || InvocationReader::functionName($node) !== 'class_alias') {
            return null;
        }
        $arguments = $node->isFirstClassCallable() ? [] : $node->getArgs();

        return new ClassAliasData($this->named($arguments, 0, 'class'), $this->named($arguments, 1, 'alias'));
    }

    /**
     * Returns the class name an argument of class_alias() certainly is.
     *
     * @param array<Node\Arg> $arguments Arguments.
     * @param int $position Position of the parameter.
     * @param string $parameter Its name.
     * @return string|null Lower-case fully qualified name, or null when it is computed.
     */
    private function named(array $arguments, int $position, string $parameter): ?string
    {
        foreach ($arguments as $index => $argument) {
            if ($argument->unpack) {
                return null;
            }
            if ($argument->name === null ? $index === $position : $argument->name->toString() === $parameter) {
                return LiteralClassName::of($argument->value);
            }
        }

        return null;
    }
}
