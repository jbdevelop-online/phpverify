<?php

declare(strict_types=1);

namespace PHPVerify\Verification;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;
use PHPVerify\Analysis\Heap\ArrayWrapperScanner;
use PHPVerify\Analysis\Heap\CallableVariableScanner;
use PHPVerify\Analysis\Heap\ClosureRebindingScanner;
use PHPVerify\Analysis\Heap\HydrationScanner;
use PHPVerify\Analysis\Heap\PropertyWriteScanner;
use PHPVerify\Analysis\Heap\ReflectionScanner;

/**
 * Finds the code of a source that may change the properties of any object, private ones included, or create one without
 * its constructor, wherever it is: code that may walk or convert an object, wrap one in an ArrayObject, bind a closure to
 * one, use reflection, fill objects with data or run code the source does not show.
 */
final readonly class ForeignWriteScanner
{
    /**
     * @param PropertyWriteScanner $writes Finds code that walks or converts objects.
     * @param ArrayWrapperScanner $wrappers Finds code that wraps objects.
     * @param ClosureRebindingScanner $rebindings Finds code that binds closures.
     * @param ReflectionScanner $reflections Finds code that uses reflection.
     * @param HydrationScanner $hydrations Finds code that fills objects with data.
     * @param CallableVariableScanner $variables Finds calls that certainly do none of this.
     */
    public function __construct(
        private PropertyWriteScanner $writes = new PropertyWriteScanner(),
        private ArrayWrapperScanner $wrappers = new ArrayWrapperScanner(),
        private ClosureRebindingScanner $rebindings = new ClosureRebindingScanner(),
        private ReflectionScanner $reflections = new ReflectionScanner(),
        private HydrationScanner $hydrations = new HydrationScanner(),
        private CallableVariableScanner $variables = new CallableVariableScanner(),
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
        $harmless = $this->variables->harmlessCalls($nodes);
        $mayHarm = static fn (Node $node): bool => !isset($harmless[spl_object_id($node)]);
        $causes = array_fill_keys(array_map(spl_object_id(...), [
            ...array_filter($this->reflections->findReflections($nodes), $mayHarm),
            ...$this->rebindings->findRebindings($nodes),
            ...$this->hydrations->findHydrations($nodes),
            ...(new NodeFinder())->findInstanceOf($nodes, Expr\Eval_::class),
        ]), true);
        foreach ($nodes as $node) {
            $walks = array_filter($this->writes->findWalks([$node]), $mayHarm);
            $others = $causes === [] ? [] : (new NodeFinder())->find([$node], static fn (Node $found): bool => isset($causes[spl_object_id($found)]));
            $lines = array_map(static fn (Node $cause): int => $cause->getStartLine(), [...$walks, ...$this->wrappers->findWraps([$node]), ...$others]);
            sort($lines);
            $path = $node->getAttribute(VerificationScope::PATH_ATTRIBUTE);
            array_push($locations, ...array_map(static fn (int $line): string => $path === null ? "line {$line}" : "{$path}:{$line}", $lines));
        }

        return array_values(array_unique($locations));
    }
}
