<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Data;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * The model of a class declared in the analysed source: its instance properties and methods, its place among the
 * classes it extends and that extend it, and what of its state cannot be modelled.
 */
final readonly class ClassModelData
{
    /**
     * @param string $key Lower-case fully qualified name.
     * @param string $name Fully qualified name as declared.
     * @param int $id Class tag of its own objects in the heap, unique within the source.
     * @param Stmt\Class_ $declaration Class declaration.
     * @param array<string, PropertyModelData> $properties Instance properties its code can name, inherited ones included, by name.
     * @param array<string, Stmt\ClassMethod> $methods Methods it declares by lower-case name.
     * @param list<Expr> $invariants Validated invariant expressions over `$this` it declares.
     * @param array<string, Expr> $transitions Validated transition expressions over `$this` and its entry state it declares, by their text.
     * @param self|null $parent Model of the class it extends; null without one, or when the source does not declare it.
     * @param list<int>|null $ids Class tags of the objects that are instances of it, those of subclasses included; null when subclasses may be unknown.
     * @param array<string, string> $unavailable Why reading or writing other declared properties cannot be modelled, by name.
     */
    public function __construct(
        public string $key,
        public string $name,
        public int $id,
        public Stmt\Class_ $declaration,
        public array $properties,
        public array $methods,
        public array $invariants = [],
        public array $transitions = [],
        public ?self $parent = null,
        public ?array $ids = null,
        public array $unavailable = [],
    ) {}

    /**
     * Lists the models of the class and of the classes it extends.
     *
     * @return non-empty-list<self> The class itself first.
     */
    public function lineage(): array
    {
        return [$this, ...$this->parent?->lineage() ?? []];
    }

    /**
     * Lists the state of an object: the properties the class can name and the private ones of the classes it extends.
     *
     * @return list<PropertyModelData> Properties, one for each heap slot.
     */
    public function slots(): array
    {
        $slots = [];
        foreach ($this->lineage() as $class) {
            foreach ($class->properties as $property) {
                $slots[$property->slot()] ??= $property;
            }
        }

        return array_values($slots);
    }

    /**
     * Lists the properties that make up the state of an object under distinct names: private ones of parents, which other
     * properties may be called like, are told apart by the class that declares them.
     *
     * @return array<string, PropertyModelData> Properties by name, those this class can access first.
     */
    public function state(): array
    {
        $state = $this->properties;
        foreach ($this->slots() as $property) {
            if (($state[$property->name] ?? null)?->slot() !== $property->slot()) {
                $state["{$property->ownerId}.{$property->name}"] = $property;
            }
        }

        return $state;
    }

    /**
     * Tells whether an invariant or transition of the class reads a property, so that only the object's own methods may write it.
     *
     * @param string $name Property name.
     * @return bool True when some invariant or transition, inherited ones included, reads `$this->name`.
     */
    public function constrains(string $name): bool
    {
        $rules = array_merge(...array_map(static fn (self $class): array => [...$class->invariants, ...array_values($class->transitions)], $this->lineage()));
        $reads = (new NodeFinder())->findFirst($rules, static fn (Node $node): bool => $node instanceof Expr\PropertyFetch
            && $node->name instanceof Node\Identifier && $node->name->toString() === $name);

        return $reads !== null;
    }

    /**
     * Tells whether the class or one it extends declares an invariant.
     *
     * @return bool True when its objects must satisfy one.
     */
    public function hasInvariants(): bool
    {
        return $this->invariants !== [] || $this->parent?->hasInvariants() === true;
    }

    /**
     * Tells whether the class or one it extends declares a transition.
     *
     * @return bool True when its methods must satisfy one.
     */
    public function hasTransitions(): bool
    {
        return $this->transitions !== [] || $this->parent?->hasTransitions() === true;
    }

    /**
     * Returns an instance property the class can name.
     *
     * @param string $name Property name without the dollar sign.
     * @return PropertyModelData|null Property, or null when the class has none of that name or it cannot be modelled.
     */
    public function property(string $name): ?PropertyModelData
    {
        return $this->properties[$name] ?? null;
    }

    /**
     * Returns a method of the class.
     *
     * @param string $name Method name in any case.
     * @return Stmt\ClassMethod|null The method it declares or inherits; null when it has none of that name.
     */
    public function method(string $name): ?Stmt\ClassMethod
    {
        $inherited = $this->parent?->method($name);

        return $this->methods[strtolower($name)] ?? ($inherited?->isPrivate() === true ? null : $inherited);
    }

    /**
     * Lists the methods callable on the class's objects from outside, inherited ones included.
     *
     * @return array<string, Stmt\ClassMethod> Methods by lower-case name, its own first.
     */
    public function allMethods(): array
    {
        return $this->methods + array_filter($this->parent?->allMethods() ?? [], static fn (Stmt\ClassMethod $method): bool => !$method->isPrivate());
    }

    /**
     * Lists the properties whose state only the class's own code, or that of related classes, can change, so that
     * well-formedness covers them.
     *
     * @return list<PropertyModelData> Properties that are not public and writable from outside.
     */
    public function guarded(): array
    {
        return array_values(array_filter($this->slots(), static fn (PropertyModelData $property): bool => !$property->externallyMutable));
    }
}
