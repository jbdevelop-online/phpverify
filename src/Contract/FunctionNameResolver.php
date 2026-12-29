<?php

declare(strict_types=1);

namespace PHPVerify\Contract;

use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Decides which function an unqualified name in a namespace denotes, as far as the analysed source tells.
 *
 * PHP calls the function of the namespace if it is declared, and the global one otherwise. A function that the calling
 * file declares is the one of the namespace. One that only another file declares is uncertain, since that file need not
 * be loaded. If no analysed file declares it, not even conditionally, the global function is called. This assumes that
 * code outside the analysed source does not declare it either, so the name records the function assumed undeclared; where
 * an analysed file could not be read, nothing is assumed and the name is uncertain.
 */
final readonly class FunctionNameResolver
{
    /** Attribute in which php-parser's name resolver leaves the namespaced form of a name it cannot resolve. */
    private const string NAMESPACED = 'namespacedName';

    /** Attribute of a resolved name holding the namespaced function assumed not to be declared. */
    private const string UNDECLARED = 'assumedUndeclared';

    /**
     * @param array<string, true> $own Lower-case names of the functions the calling file declares anywhere.
     * @param array<string, true> $declared Lower-case names of the functions any analysed file declares anywhere.
     * @param bool $complete Whether $declared covers every file to be analysed.
     */
    public function __construct(private array $own, private array $declared, private bool $complete = true) {}

    /**
     * Resolves the unqualified function calls among nodes in place.
     *
     * @param list<Node> $nodes Nodes whose other names are resolved.
     */
    public function resolve(array $nodes): void
    {
        foreach ((new NodeFinder())->findInstanceOf($nodes, FuncCall::class) as $call) {
            $namespaced = $call->name instanceof Name ? $call->name->getAttribute(self::NAMESPACED) : null;
            $key = $namespaced instanceof Name ? $namespaced->toLowerString() : null;
            if (!$call->name instanceof Name || $key === null || isset($this->own[$key])) {
                continue;
            }
            if (!$this->complete || isset($this->declared[$key])) {
                $call->name->setAttribute(self::NAMESPACED, null);
            } else {
                $call->name = new Name\FullyQualified($call->name->toString(), [self::UNDECLARED => $namespaced->toString()] + array_diff_key($call->name->getAttributes(), [self::NAMESPACED => true]));
            }
        }
    }

    /**
     * Lists the functions whose absence the resolved calls among nodes rest on.
     *
     * @param list<Node> $nodes Nodes after {@see resolve()}.
     * @return list<string> Distinct fully qualified names in alphabetical order, spelled as first called.
     */
    public static function assumedUndeclaredIn(array $nodes): array
    {
        $names = [];
        foreach ((new NodeFinder())->findInstanceOf($nodes, FuncCall::class) as $call) {
            $name = $call->name->getAttribute(self::UNDECLARED);
            if (is_string($name)) {
                $names[strtolower($name)] ??= $name;
            }
        }
        ksort($names);

        return array_values($names);
    }

    /**
     * Lists the functions declared among nodes, conditional and nested ones included.
     *
     * @param list<Node> $nodes Name-resolved nodes of a file.
     * @return array<string, true> Lower-case fully qualified names as keys.
     */
    public static function declaredIn(array $nodes): array
    {
        $names = array_map(static fn (Stmt\Function_ $function): string => $function->namespacedName?->toLowerString() ?? '', (new NodeFinder())->findInstanceOf($nodes, Stmt\Function_::class));

        return array_fill_keys($names, true);
    }
}
