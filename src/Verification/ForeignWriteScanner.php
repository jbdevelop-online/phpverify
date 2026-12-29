<?php

declare(strict_types=1);

namespace PHPVerify\Verification;

use PhpParser\Node;
use PHPVerify\Analysis\Heap\ArrayWrapperScanner;
use PHPVerify\Analysis\Heap\ClosureCallScanner;
use PHPVerify\Analysis\Heap\PropertyWriteScanner;

/**
 * Finds the code of a source that may change the properties of any object, private ones included, wherever it is: code
 * that may walk or convert an object or wrap one in an ArrayObject.
 */
final readonly class ForeignWriteScanner
{
    /**
     * @param PropertyWriteScanner $writes Finds code that walks or converts objects.
     * @param ArrayWrapperScanner $wrappers Finds code that wraps objects.
     * @param ClosureCallScanner $closures Finds calls that certainly do neither.
     */
    public function __construct(
        private PropertyWriteScanner $writes = new PropertyWriteScanner(),
        private ArrayWrapperScanner $wrappers = new ArrayWrapperScanner(),
        private ClosureCallScanner $closures = new ClosureCallScanner(),
    ) {}

    /**
     * Locates such code.
     *
     * @param list<Node> $nodes Name-resolved top-level nodes of the whole analysed source.
     * @return list<string> Files and lines in source order; empty when no code may change the properties of any object.
     */
    public function locate(array $nodes): array
    {
        $locations = [];
        $harmless = $this->closures->harmlessCalls($nodes);
        foreach ($nodes as $node) {
            $walks = array_filter($this->writes->findWalks([$node]), static fn (Node $walk): bool => !isset($harmless[spl_object_id($walk)]));
            $lines = array_map(static fn (Node $cause): int => $cause->getStartLine(), [...$walks, ...$this->wrappers->findWraps([$node])]);
            sort($lines);
            $path = $node->getAttribute(VerificationScope::PATH_ATTRIBUTE);
            array_push($locations, ...array_map(static fn (int $line): string => $path === null ? "line {$line}" : "{$path}:{$line}", $lines));
        }

        return array_values(array_unique($locations));
    }
}
