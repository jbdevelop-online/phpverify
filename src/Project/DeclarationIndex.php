<?php

declare(strict_types=1);

namespace PHPVerify\Project;

use PhpParser\Node;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PHPVerify\Contract\Data\ProjectEvidenceData;
use PHPVerify\Contract\Data\LexicalScopeData;
use PHPVerify\Contract\FunctionNameResolver;
use PHPVerify\Project\Data\OpenNamesData;

/**
 * Declarations of separately parsed files, shared so that one file can use the contracts of another.
 *
 * Every file keeps its own nodes, whose names were resolved with the namespace and imports of that file alone.
 * Which files a program loads, and in which order, is not known. A name declared in more than one file is therefore
 * ambiguous, whatever kind of declaration uses it and even if one is conditional. FunctionNameResolver
 * decides what an unqualified call in a namespace invokes.
 */
final class DeclarationIndex
{
    /** @var list<Node> */
    private readonly array $nodes;

    private readonly ProjectEvidenceData $outside;

    /**
     * @param list<list<Node>> $files Name-resolved top-level nodes of each file.
     * @param ProjectEvidenceData $outside What is known about code outside these files.
     * @param array<string, DeclarationText> $unparsed Texts of further files of the source that cannot be parsed, by path.
     */
    public function __construct(array $files, ProjectEvidenceData $outside, array $unparsed = [])
    {
        $open = $unparsed === [] ? null : OpenNamesData::of($files);
        foreach ($unparsed as $path => $text) {
            $outside = $open === null ? $outside : $outside->with($path, $text->functions($open), $text->extendedClasses($open));
        }
        $this->outside = $outside;
        $declared = array_map($this->declaredNames(...), $files);
        $counts = array_count_values(array_merge(...array_map(array_keys(...), $declared)));
        $shared = array_filter($counts, static fn (int $count): bool => $count > 1);
        $functions = array_map(FunctionNameResolver::declaredIn(...), $files);
        $all = array_merge(...$functions);
        foreach ($files as $index => $nodes) {
            $this->resolveFunctions($nodes, new FunctionNameResolver($functions[$index], $all, $outside));
        }

        $nodes = array_merge(...$files);
        $this->nodes = $shared === [] ? $nodes : [...$nodes, ...$this->ambiguous($nodes, $shared)];
    }

    /**
     * Returns the top-level nodes of all files, listing a declaration with an ambiguous name twice so that
     * registries, which never resolve a repeated name, do not resolve it.
     *
     * @return list<Node> Nodes in file order.
     */
    public function nodes(): array
    {
        return $this->nodes;
    }

    /**
     * Returns what is known about code that is not analysed, files of the source that cannot be parsed included.
     *
     * @return ProjectEvidenceData Evidence.
     */
    public function outside(): ProjectEvidenceData
    {
        return $this->outside;
    }

    /**
     * Lists the names one file declares, functions apart from classes, interfaces, traits and enums.
     *
     * @param list<Node> $nodes Nodes of the file.
     * @return array<string, true> Keys of the declared names, conditional and nested declarations included.
     */
    private function declaredNames(array $nodes): array
    {
        $names = [];
        foreach ((new NodeFinder())->find($nodes, static fn (Node $node): bool => self::key($node) !== null) as $node) {
            $names[(string) self::key($node)] = true;
        }

        return $names;
    }

    /**
     * Resolves the unqualified function calls of a file, and lets its contracts resolve theirs in the same way.
     *
     * @param list<Node> $nodes Nodes of the file.
     * @param FunctionNameResolver $functions Resolver for the file.
     */
    private function resolveFunctions(array $nodes, FunctionNameResolver $functions): void
    {
        $functions->resolve($nodes);
        foreach ((new NodeFinder())->find($nodes, static fn (Node $node): bool => LexicalScopeData::of($node) !== null) as $node) {
            LexicalScopeData::of($node)?->withFunctions($functions)->record($node);
        }
    }

    /**
     * Lists the top-level declarations whose names several files declare.
     *
     * @param list<Node> $nodes Top-level nodes or namespace members.
     * @param array<string, int> $shared Ambiguous names.
     * @return list<Node> Declarations.
     */
    private function ambiguous(array $nodes, array $shared): array
    {
        $found = [];
        foreach ($nodes as $node) {
            $found[] = $node instanceof Stmt\Namespace_
                ? $this->ambiguous(array_values($node->stmts), $shared)
                : (isset($shared[self::key($node) ?? '']) ? [$node] : []);
        }

        return array_merge(...$found);
    }

    /**
     * Returns the key of a declaration's name.
     *
     * @param Node $node Any node.
     * @return string|null Key, or null for other nodes and anonymous classes.
     */
    private static function key(Node $node): ?string
    {
        return match (true) {
            $node instanceof Stmt\Function_ && $node->namespacedName !== null => self::functionKey($node->namespacedName),
            $node instanceof Stmt\ClassLike && $node->namespacedName !== null => 'class ' . $node->namespacedName->toLowerString(),
            default => null,
        };
    }

    /**
     * Returns the key of a function name.
     *
     * @param Name $name Fully qualified function name.
     * @return string Key.
     */
    private static function functionKey(Name $name): string
    {
        return 'function ' . $name->toLowerString();
    }
}
