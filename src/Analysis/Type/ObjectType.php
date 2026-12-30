<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Type;

use PHPVerify\Analysis\Data\ClassModelData;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\PropertyModelData;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Semantics\IntegerSemanticsInterface;
use PHPVerify\Analysis\Smt\SmtBuilder;

/**
 * Type of references to objects of one final class declared in the analysed source.
 *
 * A value is the identity of an object, never its state: the state lives in the heap, so assigning or passing
 * a reference copies only the identity. Identity (`===`) compares references.
 */
final readonly class ObjectType implements TypeInterface
{
    /**
     * @param string $key Lower-case fully qualified class name.
     * @param string $className Fully qualified class name as declared.
     * @param ClassModelsInterface $classes Classes resolving the model.
     */
    public function __construct(public string $key, public string $className, private ClassModelsInterface $classes) {}

    /**
     * Returns the object type of a value's type, looking through a nullable type.
     *
     * @param TypeInterface $type Value type.
     * @return ObjectType|null Object type, or null for values that are not object references.
     */
    public static function of(TypeInterface $type): ?self
    {
        return match (true) {
            $type instanceof self => $type,
            $type instanceof NullableType && $type->inner instanceof self => $type->inner,
            default => null,
        };
    }

    /**
     * Returns the model of the class.
     *
     * @return ClassModelData Class model.
     * @throws UnsupportedException When objects of the class cannot be modelled.
     */
    public function model(): ClassModelData
    {
        return $this->classes->model($this->key);
    }

    /** @inheritDoc */
    public function name(): string
    {
        return $this->className;
    }

    /** @inheritDoc */
    public function smtSort(): string
    {
        return 'Int';
    }

    /** @inheritDoc */
    public function equals(TypeInterface $other): bool
    {
        return $other instanceof self && $other->key === $this->key;
    }

    /** @inheritDoc */
    public function domain(string $term, IntegerSemanticsInterface $integers): string
    {
        return SmtBuilder::apply('>=', $term, SmtBuilder::integer(1));
    }

    /** @inheritDoc */
    public function nullness(string $term): string
    {
        return SmtBuilder::false();
    }

    /** @inheritDoc */
    public function withoutNull(ExpressionData $value): ExpressionData
    {
        return $value;
    }

    /** @inheritDoc */
    public function falsy(string $term): string
    {
        return SmtBuilder::false();
    }

    /** @inheritDoc */
    public function stringValue(string $term): string
    {
        throw new UnsupportedException("Unsupported conversion of {$this->name()} to string.");
    }

    /** @inheritDoc */
    public function identical(string $left, string $right): string
    {
        return SmtBuilder::apply('=', $left, $right);
    }

    /**
     * Returns the type of the same objects as instances of a class they inherit from.
     *
     * @param string $key Lower-case fully qualified name of the class.
     * @return self|null Type, or null when this class is not that class and does not extend it.
     */
    public function as(string $key): ?self
    {
        foreach ($this->model()->lineage() as $class) {
            if ($class->key === $key) {
                return new self($class->key, $class->name, $this->classes);
            }
        }

        return null;
    }

    /**
     * Lists the types of the same objects as instances of the class and of each class it extends.
     *
     * @return non-empty-list<self> This type first.
     */
    public function lineage(): array
    {
        return array_map(fn (ClassModelData $class): self => new self($class->key, $class->name, $this->classes), $this->model()->lineage());
    }

    /**
     * Lists the types of the known subclasses an object of the type may be of.
     *
     * @return list<self> Types; none where others may exist, since then no code relies on which one it is.
     */
    public function subtypes(): array
    {
        return $this->model()->ids === null ? [] : array_map(fn (ClassModelData $class): self => new self($class->key, $class->name, $this->classes), $this->classes->descendants($this->key));
    }

    /**
     * Lists the properties a change of a whole object may concern, whichever subclass it is of.
     *
     * @return list<PropertyModelData> Properties of the class, the classes it extends and its known subclasses, one for each heap slot.
     */
    public function slots(): array
    {
        $slots = [];
        foreach (array_merge(...array_map(static fn (ClassModelData $class): array => $class->slots(), $this->instances())) as $property) {
            $slots[$property->slot()] ??= $property;
        }

        return array_values($slots);
    }

    /**
     * Lists the known classes an object of the type may be of.
     *
     * @return non-empty-list<ClassModelData> The class itself first.
     */
    public function instances(): array
    {
        return [$this->model(), ...$this->classes->descendants($this->key)];
    }

    /** @inheritDoc */
    public function accept(ExpressionData $value): ExpressionData
    {
        $object = $value->isPresent() ? $value->withoutNull() : $value;

        return $object->sort instanceof self && !$object->sort->equals($this) && $object->sort->as($this->key) !== null
            ? new ExpressionData($this, $object->term, $object->safe)
            : $value->requireSort($this);
    }
}
