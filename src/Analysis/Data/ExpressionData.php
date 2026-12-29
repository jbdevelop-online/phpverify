<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Data;

use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Semantics\FloatSemantics;
use PHPVerify\Analysis\Semantics\TruthTest;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\ArrayType;
use PHPVerify\Analysis\Type\FloatType;
use PHPVerify\Analysis\Type\NullableType;
use PHPVerify\Analysis\Type\TypeInterface;
use PHPVerify\Analysis\Type\UnionType;

/**
 * Compiled expression: SMT term, its sort and the condition under which evaluating it is safe.
 */
final readonly class ExpressionData
{
    public string $safe;

    /**
     * @param TypeInterface $sort Type of the term's value.
     * @param string $term SMT term denoting the value.
     * @param string|null $safe SMT condition for safe evaluation; null means always safe.
     * @param bool $present Whether a value of a nullable type is known not to be null wherever it is evaluated.
     */
    public function __construct(
        public TypeInterface $sort,
        public string $term,
        ?string $safe = null,
        public bool $present = false,
    ) {
        $this->safe = $safe ?? SmtBuilder::true();
    }

    /**
     * Asserts the expression has the given type, which a nullable value known not to be null also has when it is the inner one.
     *
     * @param TypeInterface $sort Required type.
     * @return self Expression of the type.
     * @throws UnsupportedException When the type differs.
     */
    public function requireSort(TypeInterface $sort): self
    {
        return match (true) {
            $this->sort->equals($sort) => $this,
            $this->present && $this->sort instanceof NullableType && $this->sort->inner->equals($sort) => $this->sort->withoutNull($this),
            $this->sort instanceof NullableType && $this->sort->inner->equals($sort) => throw new UnsupportedException("Expected {$sort->name()}, got {$this->sort->name()}: no test before this excludes null."),
            $this->sort instanceof UnionType && $this->convertsTo($sort) => $this->convertTo($sort),
            $this->sort instanceof UnionType && $this->sort->admits($sort) => throw new UnsupportedException("Expected {$sort->name()}, got {$this->sort->name()}: no test before this excludes the other types."),
            default => throw new UnsupportedException("Expected {$sort->name()}, got {$this->sort->name()}."),
        };
    }

    /**
     * Converts the expression to a type that accepts its values unchanged, such as a declared return type.
     *
     * @param TypeInterface $type Target type.
     * @return self Expression of the target type.
     * @throws UnsupportedException When the target type does not accept the expression's values.
     */
    public function convertTo(TypeInterface $type): self
    {
        return $this->sort instanceof UnionType && !$type instanceof UnionType && !$type->equals($this->sort)
            ? $this->sort->distribute($this, static fn (self $value): self => $type->accept($value))
            : $type->accept($this);
    }

    /**
     * Converts the value as PHP does when it is passed, returned or assigned to a property as a declared type.
     *
     * @param TypeInterface $type Declared type.
     * @return self Value of that type; an int becomes a float where the type admits only floats.
     * @throws UnsupportedException When values of the expression's type are not values of the declared type.
     */
    public function assignedTo(TypeInterface $type): self
    {
        return match (true) {
            $this->sort instanceof ArrayType && $type instanceof ArrayType => $this->sort->assigned($this, $type),
            !FloatType::widensIntegers($type) => $this->convertTo($type),
            $this->sort === SortEnum::Int => $type->accept(FloatSemantics::of($this)),
            $this->sort instanceof UnionType => $this->sort->distribute($this, static fn (self $value): self => $value->assignedTo($type)),
            $this->sort instanceof NullableType && $this->sort->inner === SortEnum::Int => $this->convertTo(UnionType::of([$this->sort, new FloatType()]))->assignedTo($type),
            default => $this->convertTo($type),
        };
    }

    /**
     * Tells whether evaluation is unconditionally safe.
     *
     * @return bool True when the safety condition is the true literal.
     */
    public function isSafe(): bool
    {
        return $this->safe === SmtBuilder::true();
    }

    /**
     * Tells whether a type accepts the expression's values unchanged, as convertTo() requires.
     *
     * @param TypeInterface $type Candidate type.
     * @return bool True when convertTo() succeeds.
     */
    public function convertsTo(TypeInterface $type): bool
    {
        try {
            $this->convertTo($type);

            return true;
        } catch (UnsupportedException) {
            return false;
        }
    }

    /**
     * Returns the condition under which PHP treats the value as true.
     *
     * @return string Boolean SMT term.
     * @throws UnsupportedException When the type has no supported truth value.
     */
    public function truth(): string
    {
        return $this->sort->equals(SortEnum::Bool) ? $this->term : SmtBuilder::not($this->sort->falsy($this->term));
    }

    /**
     * Returns the value as PHP tests it in a condition.
     *
     * @return self Boolean, safe where the value is and PHP converts it without a warning.
     */
    public function asCondition(): self
    {
        return new self(SortEnum::Bool, $this->truth(), SmtBuilder::and($this->safe, TruthTest::isSilent($this)));
    }

    /**
     * Returns the same value without its safety condition, for use once the path implies it.
     *
     * @return self Expression that is unconditionally safe.
     */
    public function withoutSafety(): self
    {
        return new self($this->sort, $this->term, present: $this->present);
    }

    /**
     * Returns the same value whose safety additionally requires a condition.
     *
     * @param string $condition Boolean SMT term evaluation must also satisfy.
     * @return self Value with the strengthened safety condition.
     */
    public function withSafety(string $condition): self
    {
        return new self($this->sort, $this->term, SmtBuilder::and($this->safe, $condition), $this->present);
    }

    /**
     * Tells whether the value is known not to be null, by its type, its term or the tests before it.
     *
     * @return bool False when it may be null.
     */
    public function isPresent(): bool
    {
        return $this->present || $this->sort->nullness($this->term) === SmtBuilder::false();
    }

    /**
     * Returns the value as one of its inner type, for use only where it is not null.
     *
     * @return self Inner value of a value of a nullable type, or the same value of any other type.
     */
    public function withoutNull(): self
    {
        return $this->sort instanceof NullableType || $this->sort instanceof UnionType ? $this->sort->withoutNull($this) ?? $this : $this;
    }

    /**
     * Returns the same value known not to be null.
     *
     * @return self Value usable as one of the inner type.
     */
    public function present(): self
    {
        return new self($this->sort, $this->term, $this->safe, true);
    }
}
