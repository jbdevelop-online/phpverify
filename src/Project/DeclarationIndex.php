<?php

declare(strict_types=1);

namespace PHPVerify\Project;

use PhpParser\Node\Stmt;
use PhpParser\Node;
use PHPVerify\Contract\Data\ClassOutlineData;
use PHPVerify\Contract\Data\ProjectEvidenceData;
use PHPVerify\Contract\FunctionNameResolver;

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
     * @param ProjectSource $source Files.
     * @param ProjectEvidenceData $outside What is known about code outside these files.
     */
    public function __construct(ProjectSource $source, ProjectEvidenceData $outside)
    {
        $syntax = new SourceSyntax();
        $unparsed = array_filter($source->files, static fn (SourceFile $file): bool => $file->error !== null && $syntax->mayLoad($file->file->source));
        $open = $unparsed === [] ? null : $source->openNames();
        foreach ($unparsed as $file) {
            $text = new DeclarationText($file->file->source);
            $outside = $open === null ? $outside : $outside->with($file->file->path, $text->functions($open));
        }
        $this->outside = $outside->gap === null && $outside->subclasses === null ? $outside->withSubclasses(self::subclasses($source)) : $outside;
        $counts = $all = [];
        foreach ($source->files as $file) {
            foreach (self::keys($file) as $key) {
                $counts[$key] = ($counts[$key] ?? 0) + 1;
            }
            $all += $file->summary->functions ?? [];
        }
        $shared = array_filter($counts, static fn (int $count): bool => $count > 1);
        foreach ($source->files as $file) {
            $file->resolveFunctions(new FunctionNameResolver($file->summary->functions ?? [], $all, $outside));
        }

        $nodes = array_merge(...array_map(static fn (SourceFile $file): array => $file->nodes(), $source->relevant));
        $this->nodes = $shared === [] ? $nodes : [...$nodes, ...$this->ambiguous($nodes, $shared)];
    }

    /**
     * Lists the classes that may extend one of the source although the analysis does not see it, where no other code exists.
     *
     * @param ProjectSource $source Files.
     * @return array<string, list<ClassOutlineData>> Classes by the one they may extend; under an empty name those that may extend any.
     */
    private static function subclasses(ProjectSource $source): array
    {
        $files = array_column(array_map(static fn (SourceFile $file): array => [$file->file->path, $file], $source->files), 1, 0);
        $classes = new DeclaredClasses(static fn (string $path): SourceText => SourceText::of($files[$path]->file->source));
        foreach ($files as $path => $file) {
            $classes->add((string) $path, SourceText::of($file->file->source));
        }

        return (new SubclassIndex($classes))->subclasses($source->openNames(), array_map(static fn (): bool => true, array_filter($files, static fn (SourceFile $file): bool => $file->isSettled)));
    }

    /**
     * Returns the top-level nodes of the files a contract may depend on, listing a declaration with an ambiguous name twice so that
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
     * @param SourceFile $file File.
     * @return list<string> Keys of the declared names, conditional and nested declarations included.
     */
    private static function keys(SourceFile $file): array
    {
        return [
            ...array_map(static fn (int|string $name): string => "function {$name}", array_keys($file->summary->functions ?? [])),
            ...array_map(static fn (int|string $name): string => "class {$name}", array_keys($file->summary->classes ?? [])),
        ];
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
            $node instanceof Stmt\Function_ && $node->namespacedName !== null => 'function ' . $node->namespacedName->toLowerString(),
            $node instanceof Stmt\ClassLike && $node->namespacedName !== null => 'class ' . $node->namespacedName->toLowerString(),
            default => null,
        };
    }
}
