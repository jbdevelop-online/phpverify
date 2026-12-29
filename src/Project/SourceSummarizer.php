<?php

declare(strict_types=1);

namespace PHPVerify\Project;

use PhpParser\Node;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PHPVerify\Contract\FunctionNameResolver;
use PHPVerify\Project\Data\SourceSummaryData;
use PHPVerify\Verification\ForeignWriteScanner;

/**
 * Extracts from the syntax tree of a file what the analysis of other files may need.
 */
final readonly class SourceSummarizer
{
    /**
     * @param ForeignWriteScanner $writes Finds what judging any code of the source requires.
     */
    public function __construct(private ForeignWriteScanner $writes = new ForeignWriteScanner()) {}

    /**
     * Summarizes a file.
     *
     * @param list<Node> $nodes Name-resolved top-level nodes.
     * @return SourceSummaryData Summary.
     */
    public function summarize(array $nodes): SourceSummaryData
    {
        $classes = $constants = $parents = [];
        foreach ((new NodeFinder())->find($nodes, static fn (Node $node): bool => $node instanceof Stmt\ClassLike || $node instanceof Stmt\Const_) as $node) {
            if ($node instanceof Stmt\Const_) {
                $constants += array_fill_keys(array_map(static fn (Node\Const_ $constant): string => $constant->namespacedName?->toLowerString() ?? $constant->name->toLowerString(), $node->consts), true);
                continue;
            }
            if ($node->name !== null) {
                $classes[$node->namespacedName?->toLowerString() ?? $node->name->toLowerString()] = true;
            }
            foreach ([...self::parentsOf($node), ...array_merge(...array_map(static fn (Stmt\TraitUse $use): array => $use->traits, $node->getTraitUses()))] as $parent) {
                $parents[$parent->toLowerString()] = true;
            }
        }

        return new SourceSummaryData((new NodeFinder())->findFirst($nodes, self::isContract(...)) !== null, (new NodeFinder())->findFirst($nodes, self::isDestructor(...)) !== null, FunctionNameResolver::declaredIn($nodes), $classes, $constants, $parents, $this->writes->facts($nodes));
    }

    /**
     * Lists the names through which code depends on declarations.
     *
     * Names that PHP resolves are listed fully qualified after a backslash. Contracts and documentation comments name
     * things in more ways, so every word in them that is no variable or member is listed as it is, without a namespace.
     *
     * @param list<Node> $nodes Name-resolved top-level nodes.
     * @param bool $inBodies Whether to include the bodies of functions, on which nothing outside them depends.
     * @return array<string, true> Lower-case names as keys.
     */
    public function names(array $nodes, bool $inBodies): array
    {
        $names = [];
        $pending = array_map(static fn (Node $node): array => [$node, false], $nodes);
        while ($pending !== []) {
            [$node, $inContract] = array_pop($pending);
            $documentation = $node->getDocComment()?->getText() ?? '';
            $names += self::words((string) strstr($documentation, '@')) + match (true) {
                $node instanceof Node\UseItem => $node->alias === null ? [] : [strtolower($node->name->getLast()) => true],
                $node instanceof Name => self::resolved($node),
                $node instanceof Node\Scalar\String_ && $inContract => self::words($node->value),
                $node instanceof Node\Scalar\String_ => preg_match('/^\\\\?([\w\\\\\x80-\xff]+)(::\w+)?$/D', $node->value, $match) === 1 ? ['\\' . strtolower($match[1]) => true] : [],
                default => [],
            };
            $isLeftOut = !$inBodies && ($node instanceof Stmt\Function_ || $node instanceof Stmt\ClassMethod)
                && (new NodeFinder())->findFirst($node->stmts ?? [], static fn (Node $inner): bool => $inner instanceof Stmt\ClassLike || $inner instanceof Stmt\Function_) === null;
            foreach ($node instanceof Node\UseItem ? [] : $node->getSubNodeNames() as $part) {
                if ($isLeftOut && $part === 'stmts') {
                    continue;
                }
                foreach (is_array($node->{$part}) ? $node->{$part} : [$node->{$part}] as $child) {
                    if ($child instanceof Node) {
                        $pending[] = [$child, $inContract || ($node instanceof Node\Attribute && self::isContract($node))];
                    }
                }
            }
        }

        return $names;
    }

    /**
     * Tells whether an attribute is one of this package.
     *
     * @param Node $node Any node.
     * @return bool True for an attribute named in its namespace.
     */
    private static function isContract(Node $node): bool
    {
        return $node instanceof Node\Attribute && str_starts_with($node->name->toLowerString(), 'phpverify\\');
    }

    /**
     * Tells whether a node is a destructor that does something.
     *
     * @param Node $node Any node.
     * @return bool True for one with statements.
     */
    private static function isDestructor(Node $node): bool
    {
        return $node instanceof Stmt\ClassMethod && $node->name->toLowerString() === '__destruct' && ($node->stmts ?? []) !== [];
    }

    /**
     * Lists what a name in code may stand for.
     *
     * @param Name $name Name after resolution, which leaves unqualified functions and constants open.
     * @return array<string, true> Lower-case fully qualified names after a backslash, as keys.
     */
    private static function resolved(Name $name): array
    {
        $namespaced = $name->getAttribute('namespacedName');

        return ['\\' . $name->toLowerString() => true] + ($namespaced instanceof Name ? ['\\' . $namespaced->toLowerString() => true] : []);
    }

    /**
     * Lists the words of a text that may name a class, function or constant.
     *
     * @param string $text Contract or documentation.
     * @return array<string, true> Lower-case words without namespaces as keys; neither variables nor members.
     */
    private static function words(string $text): array
    {
        preg_match_all('/(?<![$\w\x80-\xff])(?<!->|::)[\w\x80-\xff]+/', $text, $matches);

        return array_fill_keys(array_map(strtolower(...), $matches[0]), true);
    }

    /**
     * Lists what a class-like extends and implements.
     *
     * @param Stmt\ClassLike $class Class-like.
     * @return list<Name> Resolved names.
     */
    private static function parentsOf(Stmt\ClassLike $class): array
    {
        return array_values(match (true) {
            $class instanceof Stmt\Class_ => [...($class->extends === null ? [] : [$class->extends]), ...$class->implements],
            $class instanceof Stmt\Interface_ => $class->extends,
            $class instanceof Stmt\Enum_ => $class->implements,
            default => [],
        });
    }
}
