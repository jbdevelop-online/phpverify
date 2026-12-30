<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Escape;

use PhpParser\Node\Stmt;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PHPVerify\Analysis\Heap\Data\SourceFactsData;
use PHPVerify\Analysis\SourceTreeInterface;

/**
 * Finds the classes whose objects can be in values of the source whose type does not tell so.
 *
 * Only through such a value can code that writes the private properties of any object reach one of them.
 */
final class EscapeAnalysis
{
    /** Functions and methods that yield objects from places the analysis does not follow. */
    private const array REVEALING = [...TraceFlow::SOURCES, 'getclosurethis', 'getclosureusedvariables', 'getstaticvariables', 'getthis'];

    private const string EXCEPTIONS = 'throwable';

    /** @var array<string, Node|null> First escape of the objects of a class, not counting those holding them. */
    private array $escapes = [];

    private Node|false|null $revealing = null;

    /**
     * @param SourceCode $source The whole source.
     * @param TraceFlow $traces Follows call stacks.
     */
    public function __construct(private readonly SourceCode $source, private readonly TraceFlow $traces = new TraceFlow()) {}

    /**
     * Finds where an object of a class, or of a subclass, may leave the places whose declared type names the class.
     *
     * An object also escapes with one that holds it in a property.
     *
     * @param string $class Lower-case fully qualified class name.
     * @return Node|null Place, or null when no object the source has escapes.
     */
    public function escape(string $class): ?Node
    {
        return $this->revealing() ?? $this->follow($class);
    }

    /**
     * Follows the objects of a class and those that hold them.
     *
     * @param string $class Lower-case class name; that of the interface of all exceptions stands for them together.
     * @return Node|null Place where one escapes, or null.
     */
    private function follow(string $class): ?Node
    {
        $pending = [$class];
        $seen = [];
        while ($pending !== []) {
            $current = array_shift($pending);
            if (isset($seen[$current])) {
                continue;
            }
            $seen[$current] = true;
            $family = $current === self::EXCEPTIONS ? ClassFamily::ofExceptions($this->source) : new ClassFamily($this->source, $current);
            if (!array_key_exists($current, $this->escapes)) {
                $this->escapes[$current] = (new ObjectFlow($this->source, $family, $current === self::EXCEPTIONS ? new ExceptionUse($this->source, $family) : null))->escape();
            }
            if ($this->escapes[$current] !== null) {
                return $this->escapes[$current];
            }
            foreach ($this->source->properties() as $properties) {
                foreach ($properties as $property) {
                    if (!$family->isNamedBy($property->type, $property->class)) {
                        continue;
                    }
                    if ($property->class === '') {
                        return $property->type;
                    }
                    $holders = [$property->class, ...$this->users($property->class)];
                    array_push($pending, ...($current === self::EXCEPTIONS ? array_filter($holders, static fn (string $holder): bool => !$family->runs($holder)) : $holders));
                }
            }
        }

        return null;
    }

    /**
     * Lists the class-likes using a trait.
     *
     * @param string $trait Lower-case name of a class-like.
     * @return list<string> Lower-case names; none if it is no trait.
     */
    private function users(string $trait): array
    {
        $uses = static fn (Stmt\ClassLike $declaration): bool => array_filter($declaration->getTraitUses(), static fn (Stmt\TraitUse $use): bool => array_filter($use->traits, static fn (Node\Name $name): bool => $name->toLowerString() === $trait) !== []) !== [];

        return array_map(strval(...), array_keys(array_filter($this->source->classes(), static fn (array $declarations): bool => array_filter($declarations, $uses) !== [])));
    }

    /**
     * Finds code that may obtain objects of any class from call stacks, exceptions, closures and callables it does not name.
     *
     * An exception holds the arguments of the calls that ran when it was made. It is followed like any other holder.
     *
     * @return Node|null Place, or null.
     */
    public function revealing(): ?Node
    {
        $this->revealing ??= $this->findRevealing() ?? false;

        return $this->revealing === false ? null : $this->revealing;
    }

    /**
     * Looks for such code.
     *
     * @return Node|null Place, or null.
     */
    private function findRevealing(): ?Node
    {
        foreach (self::REVEALING as $name) {
            if (isset($this->source->strings()[$name])) {
                return $this->source->strings()[$name];
            }
        }
        $exception = $this->follow(self::EXCEPTIONS);
        if ($exception !== null) {
            return $exception;
        }
        $direct = array_values(array_diff(self::REVEALING, TraceFlow::SOURCES));
        $reveals = static fn (Node $node): bool => TraceFlow::calls($node, $direct);
        $candidates = array_fill_keys([...self::REVEALING, 'invoke', 'invokeargs', 'getclosure', 'fromcallable', ''], true);
        $reflects = SourceFactsData::merged(array_map(static fn (SourceTreeInterface $tree): SourceFactsData => $tree->facts(), $this->source->trees()))->providesReflection;
        foreach ($this->source->units() as $unit) {
            if (array_intersect_key($unit->members, $candidates) === []) {
                continue;
            }
            $calls = new UnnamedCalls($unit, $this->source, self::REVEALING, $reflects);
            $found = (new NodeFinder())->findFirst($unit->nodes(), static fn (Node $node): bool => $reveals($node) || $calls->makesClosure($node)) ?? $this->traces->reveals($unit, $calls);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }
}
