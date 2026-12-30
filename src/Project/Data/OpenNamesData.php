<?php

declare(strict_types=1);

namespace PHPVerify\Project\Data;

use PhpParser\Node;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * The names of a source to which other files may add: its namespaces, where they may declare functions, and its classes that
 * are not final, which they may extend.
 */
final readonly class OpenNamesData
{
    /**
     * @param array<string, true> $namespaces Lower-case namespaces as keys.
     * @param array<string, list<string>> $classes Lower-case fully qualified class names by their last part.
     */
    private function __construct(public array $namespaces, public array $classes) {}

    /**
     * Collects the names of a source.
     *
     * @param iterable<list<Node>> $files Name-resolved nodes of each file.
     * @return self Names.
     */
    public static function of(iterable $files): self
    {
        $namespaces = $classes = [];
        foreach ($files as $nodes) {
            foreach ((new NodeFinder())->find($nodes, static fn (Node $node): bool => $node instanceof Stmt\Namespace_ || $node instanceof Stmt\Class_) as $node) {
                if ($node instanceof Stmt\Namespace_ && $node->name !== null) {
                    $namespaces[$node->name->toLowerString()] = true;
                } elseif ($node instanceof Stmt\Class_ && $node->name !== null && $node->namespacedName !== null && !$node->isFinal()) {
                    $classes[$node->name->toLowerString()][] = $node->namespacedName->toLowerString();
                }
            }
        }

        return new self($namespaces, $classes);
    }

    /**
     * Lists the classes other files may extend.
     *
     * @return list<string> Lower-case fully qualified names.
     */
    public function classNames(): array
    {
        return array_merge(...array_values($this->classes));
    }

    /**
     * Tells whether other files cannot add anything.
     *
     * @return bool True without namespaces and classes to extend.
     */
    public function isEmpty(): bool
    {
        return $this->namespaces === [] && $this->classes === [];
    }
}
