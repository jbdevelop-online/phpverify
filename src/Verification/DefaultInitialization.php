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
     * Initializes the promoted properties and those with a default; the others are uninitialized.
     *
     * @param ClassModelData $class Class of the object.
     * @param HeapData $heap Heap in which the object is allocated.
     * @param string $reference SMT term of the object.
     * @param array<string, ExpressionData> $parameters Constructor parameters by name; empty without a constructor.
     * @return HeapData Heap with these properties.
     * @throws UnsupportedException When a default is not a supported, safe constant of the property's type.
     */
    public function initialize(ClassModelData $class, HeapData $heap, string $reference, array $parameters = []): HeapData
    {
        foreach ($class->properties as $property) {
            $heap = match (true) {
                $property->promoted => $heap->withStored($property, $reference, $parameters[$property->name]->convertTo($property->type)->term),
                $property->default !== null => $heap->withStored($property, $reference, $this->value($property, $property->default)),
                default => $heap->withInitialized($property, $reference, false),
            };
        }

        return $heap;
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
        $value = ($this->constant)($default)->convertTo($property->type);

        return $value->isSafe() ? $value->term : throw new UnsupportedException("Unsupported default of {$property->slot()}.");
    }
}
