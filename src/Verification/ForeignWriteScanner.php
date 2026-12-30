<?php

declare(strict_types=1);

namespace PHPVerify\Verification;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;
use PHPVerify\Analysis\Escape\MethodResolver;
use PHPVerify\Analysis\Heap\ArrayWrapperScanner;
use PHPVerify\Analysis\Heap\CallableVariableScanner;
use PHPVerify\Analysis\Heap\ClosureRebindingScanner;
use PHPVerify\Analysis\Heap\Data\SourceFactsData;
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
     * Reads what judging any file requires of this one.
     *
     * @param list<Node> $nodes Name-resolved nodes of a file of the analysed source.
     * @return SourceFactsData Facts.
     */
    public function facts(array $nodes): SourceFactsData
    {
        $database = $reflection = $writes = $unresolved = $calling = false;
        foreach ((new NodeFinder())->findInstanceOf($nodes, Node::class) as $node) {
            $database = $database || $this->hydrations->mayProvideDatabase($node);
            $reflection = $reflection || $this->reflections->mayProvideReflection($node);
            $writes = $writes || $this->rebindings->writes($node);
            $unresolved = $unresolved || $this->variables->makesUnresolvedClosure($node);
            $calling = $calling || $this->variables->declaresCallingFunction($node);
        }

        return new SourceFactsData($this->hydrations->declaredClasses($nodes), $database, $reflection, $writes, $unresolved, $calling);
    }

    /**
     * Finds code that may write the properties of an object it is given, or call something that does.
     *
     * @param list<Node> $nodes Name-resolved nodes of a file of the analysed source.
     * @param SourceFactsData $facts What is known about the whole source.
     * @return list<Node> Calls and other nodes.
     */
    public function findWrites(array $nodes, SourceFactsData $facts): array
    {
        $harmless = $this->variables->harmlessCalls($nodes, $facts);
        $mayHarm = static fn (Node $node): bool => !isset($harmless[spl_object_id($node)]);

        return [
            ...array_values(array_filter([...$this->reflections->findReflections($nodes, $facts->providesReflection), ...$this->writes->findWalks($nodes)], $mayHarm)),
            ...$this->wrappers->findWraps($nodes),
            ...($facts->writesInClosures ? $this->rebindings->findRebindings($nodes) : []),
        ];
    }

    /**
     * Finds code that may create an object of any class from data and not by its constructor, or that is not known.
     *
     * @param list<Node> $nodes Name-resolved nodes of a file of the analysed source.
     * @param SourceFactsData $facts What is known about the whole source.
     * @param MethodResolver $calls Tells which calls run methods of the source, which are judged by their own code.
     * @return list<Node> Calls and other nodes.
     */
    public function findCreations(array $nodes, SourceFactsData $facts, MethodResolver $calls): array
    {
        return [...$this->hydrations->findHydrations($nodes, $facts, $calls), ...$this->reflections->findCreations($nodes), ...(new NodeFinder())->findInstanceOf($nodes, Expr\Eval_::class)];
    }
}
