<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Escape;

use PhpParser\Node\Stmt;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PHPVerify\Analysis\Escape\Data\CodeUnitData;
use PHPVerify\Analysis\Heap\InvocationReader;

/**
 * Finds the classes whose objects can be in values of the source whose type does not tell so.
 *
 * Only through such a value can code that writes the private properties of any object reach one of them.
 */
final class EscapeAnalysis
{
    /** Functions and methods that yield objects from places the analysis does not follow. */
    private const array REVEALING = [...TraceFlow::SOURCES, 'getclosurethis', 'getclosureusedvariables', 'getstaticvariables', 'getthis'];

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
        if ($this->revealing() !== null) {
            return $this->revealing();
        }
        $pending = [$class];
        $seen = [];
        while ($pending !== []) {
            $current = array_shift($pending);
            if (isset($seen[$current])) {
                continue;
            }
            $seen[$current] = true;
            $family = new ClassFamily($this->source, $current);
            if (!array_key_exists($current, $this->escapes)) {
                $this->escapes[$current] = (new ObjectFlow($this->source, $family))->escape();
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
                    array_push($pending, $property->class, ...$this->users($property->class));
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
     * Finds code that may obtain objects of any class from call stacks, exceptions and closures.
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
        $family = ClassFamily::ofExceptions($this->source);
        $exception = (new ObjectFlow($this->source, $family, new ExceptionUse($this->source, $family)))->escape();
        if ($exception !== null) {
            return $exception;
        }
        $direct = array_values(array_diff(self::REVEALING, TraceFlow::SOURCES));
        $reveals = static fn (Node $node): bool => TraceFlow::calls($node, $direct);
        $candidates = array_fill_keys([...self::REVEALING, ...array_keys($this->source->calledValues()->parameters()), ...array_map(strtolower(...), array_keys($this->source->calledValues()->properties())), 'fromcallable', 'reflectionfunction', ''], true);
        foreach ($this->source->units() as $unit) {
            if (array_intersect_key($unit->members, $candidates) === []) {
                continue;
            }
            $names = new ComputedName($unit->nodes(), $this->source);
            $found = (new NodeFinder())->findFirst($unit->nodes(), $reveals) ?? $this->traces->reveals($unit, $names) ?? $this->givesComputedName($unit, $names);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * Finds where a unit makes the name of a function returning a call stack and lets other code call it.
     *
     * A name that the unit itself calls is no such place, since what the call returns is followed.
     *
     * @param CodeUnitData $unit Code.
     * @param ComputedName $names Tells which names the code puts together.
     * @return Node|null Place, or null.
     */
    private function givesComputedName(CodeUnitData $unit, ComputedName $names): ?Node
    {
        $invocations = new InvocationReader();
        $called = $this->source->calledValues();

        return (new NodeFinder())->findFirst($unit->nodes(), static function (Node $node) use ($names, $invocations, $called): bool {
            $given = [];
            foreach ($invocations->read($node) as $invocation) {
                $given[] = TraceFlow::isFollowed($node) ? null : $invocation->callable;
                $arguments = $invocation->arguments ?? ($node instanceof Node\Expr\CallLike ? array_map(static fn (Node\Arg $argument): Node\Expr => $argument->value, $node->getArgs()) : []);
                foreach (isset($called->parameters()[CalledValues::CLOSURE]) ? $arguments : [] as $position => $argument) {
                    $given[] = $invocation->arguments === null || isset($called->parameters()[CalledValues::CLOSURE][$position]) ? $argument : null;
                }
            }
            if ($node instanceof Node\Expr\FuncCall && $node->isFirstClassCallable()) {
                $given[] = $node->name;
            }
            if ($node instanceof Node\Expr\Assign || $node instanceof Node\Expr\AssignOp) {
                $isCalled = array_filter(CalledValues::names($node->var), static fn (string $name): bool => str_starts_with($name, '$') && isset($called->properties()[substr($name, 1)])) !== [];
                $given[] = $isCalled ? ($node instanceof Node\Expr\AssignOp ? $node : $node->expr) : null;
            }
            $function = CalledValues::called($node);
            $makesCallable = $function === 'fromcallable' || ($node instanceof Node\Expr\New_ && $node->class instanceof Node\Name && $node->class->toLowerString() === 'reflectionfunction');
            foreach ($function === '' ? [] : array_values($node->getArgs()) as $position => $argument) {
                $given[] = $makesCallable || $called->receives($function, $position, $argument) ? $argument->value : null;
            }

            return array_filter($given, static fn (?Node $callable): bool => $callable instanceof Node\Expr && $names->mayBe($callable, TraceFlow::SOURCES)) !== [];
        });
    }
}
