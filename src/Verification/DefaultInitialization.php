<?php

declare(strict_types=1);

namespace PHPVerify\Verification;

use PhpParser\Node\Expr;
use PHPVerify\Analysis\Data\ClassModelData;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\HeapData;
use PHPVerify\Analysis\Data\PropertyModelData;
use PHPVerify\Analysis\Exception\UnsupportedException;

/**
 * State in which PHP leaves the properties of a new object before any constructor code runs.
 */
final readonly class DefaultInitialization
{
    /**
     * @param \Closure(Expr): ExpressionData $constant Compiles a constant expression, such as a property default.
     */
    public function __construct(private \Closure $constant) {}

    /**
     * Initializes the properties the class's own constructor promotes and those with a default; the others are uninitialized.
     *
     * @param ClassModelData $class Class of the object.
     * @param HeapData $heap Heap in which the object is allocated.
     * @param string $reference SMT term of the object.
     * @param array<string, ExpressionData> $parameters Constructor parameters by name; empty without a constructor.
     * @param bool $promotes Whether to initialize promoted properties; otherwise they stay uninitialized, as before the constructor runs.
     * @return HeapData Heap with these properties.
     * @throws UnsupportedException When a default is not a supported, safe constant of the property's type.
     */
    public function initialize(ClassModelData $class, HeapData $heap, string $reference, array $parameters = [], bool $promotes = true): HeapData
    {
        foreach ($class->slots() as $property) {
            $heap = match (true) {
                $promotes && $this->isOwnPromotion($class, $property) => $heap->withStored($property, $reference, $parameters[$property->name]->assignedTo($property->type)->term),
                $property->default !== null => $heap->withStored($property, $reference, $this->value($property, $property->default)),
                default => $heap->withInitialized($property, $reference, false),
            };
        }

        return $heap;
    }

    /**
     * Tells whether the constructor a class declares itself promotes a parameter to a property.
     *
     * @param ClassModelData $class Class.
     * @param PropertyModelData $property Property of the class or one it extends.
     * @return bool True when creating an object of the class initializes the property before the constructor body.
     */
    private function isOwnPromotion(ClassModelData $class, PropertyModelData $property): bool
    {
        return $property->promoted && $class->property($property->name) === $property && $class->parent?->property($property->name) !== $property;
    }

    /**
     * Compiles the default of a property, which PHP evaluates as a constant expression.
     *
     * @param PropertyModelData $property Property.
     * @param Expr $default Its default.
     * @return string SMT term of the property's type.
     * @throws UnsupportedException When the default is not a supported, safe constant of the property's type.
     */
    private function value(PropertyModelData $property, Expr $default): string
    {
        $value = ($this->constant)($default)->assignedTo($property->type);

        return $value->isSafe() ? $value->term : throw new UnsupportedException("Unsupported default of {$property->slot()}.");
    }
}
