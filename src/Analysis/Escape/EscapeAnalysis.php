<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Escape;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Finds the classes whose objects can be in values of the source whose type does not tell so.
 *
 * Only through such a value can code that writes the private properties of any object reach one of them.
 */
final class EscapeAnalysis
{
    /** Functions and methods that yield objects from places the analysis does not follow. */
    private const array REVEALING = ['debug_backtrace', 'gettrace', 'getclosurethis', 'getclosureusedvariables', 'getstaticvariables', 'getthis'];

    private readonly SourceCode $source;

    /** @var array<string, Node|null> First escape of the objects of a class, not counting those holding them. */
    private array $escapes = [];

    private Node|false|null $revealing = null;

    /**
     * @param list<Node> $nodes Name-resolved nodes of the whole source.
     */
    public function __construct(private readonly array $nodes)
    {
        $this->source = new SourceCode($nodes);
    }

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
        $this->revealing ??= $this->revealing() ?? false;
        if ($this->revealing !== false) {
            return $this->revealing;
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
     * Finds code that may obtain objects from call stacks and closures.
     *
     * @return Node|null Place, or null.
     */
    private function revealing(): ?Node
    {
        foreach (self::REVEALING as $name) {
            if (isset($this->source->strings()[$name])) {
                return $this->source->strings()[$name];
            }
        }
        $isUsed = array_filter($this->source->units(), static fn (Data\CodeUnitData $unit): bool => array_intersect_key($unit->members, array_fill_keys(self::REVEALING, true)) !== []) !== [];

        return !$isUsed ? null : (new NodeFinder())->findFirst($this->nodes, static fn (Node $node): bool => match (true) {
            $node instanceof Expr\FuncCall && $node->name instanceof Node\Name => in_array(strtolower($node->name->getLast()), self::REVEALING, true),
            $node instanceof Expr\MethodCall, $node instanceof Expr\NullsafeMethodCall => $node->name instanceof Node\Identifier && in_array($node->name->toLowerString(), self::REVEALING, true),
            default => false,
        });
    }
}
