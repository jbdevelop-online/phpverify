<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Type;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Enum\TypeKindEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Semantics\IntegerSemanticsInterface;
use PHPVerify\Analysis\Smt\PhpArraySmt;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Smt\SmtTerm;
use PHPVerify\Analysis\Smt\ValueSmt;

/**
 * Values that may be of several types, such as `int|false`, `mixed` and values without a declared type.
 *
 * An operation on such a value is supported where it is for each type the value may still have there: tests such as
 * `is_int($x)` leave fewer. Objects are only references to objects of an unknown class.
 */
final readonly class UnionType implements TypeInterface, NarrowableInterface, OffsetReadableInterface
{
    /** Levels of arrays in arrays whose elements are modelled in values of unknown type. */
    private const int DEPTH = 3;

    /**
     * @param list<TypeInterface> $members Types of a single kind each, in the order of the kinds.
     * @param bool|null $boolean The only boolean, as of `false` or `true` in a declared type; null when both are values.
     */
    private function __construct(public array $members, public ?bool $boolean = null) {}

    /**
     * Returns the type of values that are of any of some types.
     *
     * @param list<TypeInterface> $types Types, which may be unions themselves.
     * @param bool|null $boolean The only boolean, as of `false` or `true` in a declared type; null when both are values.
     * @return TypeInterface The simplest type for them: a single type, a nullable type, `int|string` or a union.
     * @throws UnsupportedException When a type cannot be in a union.
     */
    public static function of(array $types, ?bool $boolean = null): TypeInterface
    {
        $members = [];
        foreach ($types as $type) {
            foreach (self::parts($type) as $member) {
                $known = array_filter($members, static fn (TypeInterface $other): bool => $other->equals($member));
                $members = $known === [] ? [...$members, $member] : $members;
            }
        }
        $boolean ??= self::commonBoolean($types);
        $isBare = static fn (string ...$kinds): bool => $boolean === null && array_map(static fn (TypeInterface $member): ?string => TypeKindEnum::of($member)?->value, self::ordered($members)) === $kinds;
        $others = array_values(array_filter($members, static fn (TypeInterface $member): bool => !$member instanceof NullType));

        return match (true) {
            count($members) === 1 && $boolean === null && !$members[0] instanceof OpaqueType => $members[0],
            $isBare('int', 'string') => new IntStringType(),
            $isBare('null', 'int', 'string') => new NullableType(new IntStringType()),
            count($members) === 2 && count($others) === 1 && $boolean === null && !$others[0] instanceof OpaqueType => new NullableType($others[0]),
            default => new self(self::generalized($members), $boolean),
        };
    }

    /**
     * Returns the only boolean among the values of some types.
     *
     * @param list<TypeInterface> $types Types.
     * @return bool|null Boolean; null when none or both are values.
     */
    private static function commonBoolean(array $types): ?bool
    {
        $booleans = array_map(static fn (TypeInterface $type): ?bool => $type instanceof self ? $type->boolean : null, array_values(array_filter($types, static fn (TypeInterface $type): bool => in_array(SortEnum::Bool, self::parts($type), true))));

        return count(array_unique($booleans, SORT_REGULAR)) === 1 ? $booleans[0] : null;
    }

    /**
     * Returns the type of values of which nothing is known, as of parameters without a type.
     *
     * @param int $depth Levels of arrays in arrays whose elements are modelled.
     * @return self `mixed`.
     */
    public static function mixed(int $depth = self::DEPTH): self
    {
        return new self([
            new NullType(), SortEnum::Bool, SortEnum::Int, new FloatType(), new ByteStringType(),
            $depth === 0 ? new OpaqueType(TypeKindEnum::Array) : new ArrayType(self::mixed($depth - 1)),
            new OpaqueType(TypeKindEnum::Object), new OpaqueType(TypeKindEnum::Resource),
        ]);
    }

    /** @inheritDoc */
    public function name(): string
    {
        $names = array_map(fn (TypeInterface $member): string => match (true) {
            $member === SortEnum::Bool => $this->boolean === null ? 'bool' : var_export($this->boolean, true),
            $member instanceof ArrayType, $member instanceof EnumType => $member instanceof EnumType ? $member->name() : 'array',
            default => TypeKindEnum::of($member)->value ?? $member->name(),
        }, $this->members);

        return count($names) === count(TypeKindEnum::cases()) ? 'mixed' : implode('|', $names);
    }

    /** @inheritDoc */
    public function smtSort(): string
    {
        return ValueSmt::SORT;
    }

    /** @inheritDoc */
    public function equals(TypeInterface $other): bool
    {
        return $other instanceof self && $other->boolean === $this->boolean && count($other->members) === count($this->members)
            && array_filter($this->members, static fn (TypeInterface $member, int $index): bool => !$member->equals($other->members[$index]), ARRAY_FILTER_USE_BOTH) === [];
    }

    /** @inheritDoc */
    public function domain(string $term, IntegerSemanticsInterface $integers): string
    {
        return $this->domainOf($term, static fn (TypeInterface $member, string $content): string => $member->domain($content, $integers));
    }

    /**
     * Builds the condition that a value is of a member type and in its domain.
     *
     * @param string $term Term of sort Value.
     * @param \Closure(TypeInterface, string): string $domain Gives the domain of a member type for a term of the type.
     * @return string Boolean SMT term.
     */
    public function domainOf(string $term, \Closure $domain): string
    {
        $isAny = array_map(TypeKindEnum::of(...), $this->members) === TypeKindEnum::cases();
        $constraints = [$isAny ? SmtBuilder::true() : SmtBuilder::or(...array_map(static fn (TypeInterface $member): string => self::isMember($member, $term), $this->members))];
        foreach ($this->members as $member) {
            $constraints[] = $member instanceof NullType || $member instanceof OpaqueType
                ? SmtBuilder::true()
                : SmtBuilder::implies(self::isMember($member, $term), $member === SortEnum::Bool && $this->boolean !== null ? SmtBuilder::apply('=', self::content($member, $term), SmtBuilder::boolean($this->boolean)) : $domain($member, self::content($member, $term)));
        }

        return SmtBuilder::and(...$constraints);
    }

    /** @inheritDoc */
    public function nullness(string $term): string
    {
        return $this->admits(new NullType()) ? ValueSmt::is(TypeKindEnum::Null, $term) : SmtBuilder::false();
    }

    /** @inheritDoc */
    public function withoutNull(ExpressionData $value): ?ExpressionData
    {
        return $this->restricted($value, array_values(array_filter($this->members, static fn (TypeInterface $member): bool => !$member instanceof NullType)));
    }

    /** @inheritDoc */
    public function falsy(string $term): string
    {
        $value = new ExpressionData($this, $term);

        return SmtBuilder::or(...array_map(fn (TypeInterface $member): string => match (true) {
            $member instanceof NullType => self::isMember($member, $term),
            $member instanceof OpaqueType && $member->kind === TypeKindEnum::Resource => SmtBuilder::false(),
            $member instanceof OpaqueType && $member->kind === TypeKindEnum::Array => SmtBuilder::and(self::isMember($member, $term), SmtBuilder::apply('=', PhpArraySmt::count(self::content($member, $term)), '0')),
            $member instanceof OpaqueType && $member->kind === TypeKindEnum::Object => throw new UnsupportedException("Unsupported condition of type {$this->name()}: PHP converts objects of some built-in classes to false. Test the type first, such as with is_object()."),
            default => SmtBuilder::and(self::isMember($member, $term), $member->falsy($this->member($value, $member)->term)),
        }, $this->members));
    }

    /** @inheritDoc */
    public function stringValue(string $term): string
    {
        return $this->distribute(new ExpressionData($this, $term), static fn (ExpressionData $value): ExpressionData => new ExpressionData(new ByteStringType(), $value->sort->stringValue($value->term)))->term;
    }

    /** @inheritDoc */
    public function identical(string $left, string $right): string
    {
        return ValueIdentity::of(new ExpressionData($this, $left), new ExpressionData($this, $right));
    }

    /** @inheritDoc */
    public function accept(ExpressionData $value): ExpressionData
    {
        $sort = $value->sort;
        $rejected = fn (): UnsupportedException => new UnsupportedException("Expected {$this->name()}, got {$sort->name()}.");
        if ($sort instanceof self) {
            $foreign = array_filter($sort->members, fn (TypeInterface $member): bool => !$this->admits($member));

            return $foreign === [] && ($this->boolean === null || $sort->boolean === $this->boolean || !$sort->admits(SortEnum::Bool)) ? new ExpressionData($this, $value->term, $value->safe) : throw $rejected();
        }
        if ($sort instanceof NullableType) {
            $inner = $this->accept($sort->withoutNull($value));

            return $this->admits(new NullType())
                ? new ExpressionData($this, SmtBuilder::select($sort->nullness($value->term), ValueSmt::wrap(TypeKindEnum::Null, ''), $inner->term), $value->safe)
                : throw $rejected();
        }
        if ($sort instanceof AbstractIntStringType) {
            [$integer, $string] = $sort->alternatives($value);

            return new ExpressionData($this, SmtBuilder::select(PhpArraySmt::isIntKey($value->term), $this->accept($integer)->term, $this->accept($string)->term), $value->safe);
        }
        $kind = TypeKindEnum::of($sort);
        if ($kind === null || !$this->admits($sort) || ($kind === TypeKindEnum::Bool && $this->boolean !== null && $value->term !== SmtBuilder::boolean($this->boolean))) {
            throw $rejected();
        }

        return new ExpressionData($this, match (true) {
            $sort instanceof OpaqueType => $value->term,
            $sort instanceof EnumType => ValueSmt::enumCase($sort->model->key, $value->term),
            $sort instanceof ArrayType => ValueSmt::wrap($kind, $this->array()->accept($value)->term),
            default => ValueSmt::wrap($kind, $value->term),
        }, $value->safe);
    }

    /**
     * Tells whether values of another type are values of this one.
     *
     * @param TypeInterface $type Type of a single kind.
     * @return bool True when it is a member, or every value of its kind is.
     */
    public function admits(TypeInterface $type): bool
    {
        return array_filter($this->members, static fn (TypeInterface $member): bool => TypeKindEnum::of($member) === TypeKindEnum::of($type) && (!$member instanceof EnumType || $member->equals($type))) !== [];
    }

    /**
     * Tells whether values of a type may be, or hold, objects of an unknown class.
     *
     * @param TypeInterface $type Any type.
     * @return bool True when they may.
     */
    public static function mayHoldAnyObject(TypeInterface $type): bool
    {
        return match (true) {
            $type instanceof self => array_filter($type->members, self::mayHoldAnyObject(...)) !== [],
            $type instanceof ArrayType => self::mayHoldAnyObject($type->value),
            $type instanceof NullableType => self::mayHoldAnyObject($type->inner),
            default => $type instanceof OpaqueType && $type->kind !== TypeKindEnum::Resource,
        };
    }

    /** @inheritDoc */
    public function narrow(ExpressionData $value, array $facts): ExpressionData
    {
        $facts = array_values(array_filter($facts, static fn (string $fact): bool => str_contains($fact, $value->term)));
        $left = $facts === [] ? $this->members : array_values(array_filter($this->members, fn (TypeInterface $member): bool => array_filter($facts, fn (string $fact): bool => $this->excludes($fact, true, $member, $value->term)) === []));

        return count($left) === count($this->members) ? $value : $this->restricted($value, $left) ?? $value;
    }

    /**
     * Applies an operation to a value separately for each type it may have.
     *
     * @param ExpressionData $value Value of this type.
     * @param \Closure(ExpressionData): ExpressionData $operation Operation on a value of one member type.
     * @return ExpressionData Its result, safe where the operation is for the value's type.
     * @throws UnsupportedException When a member type does not support the operation.
     */
    public function distribute(ExpressionData $value, \Closure $operation): ExpressionData
    {
        $results = array_map(function (TypeInterface $member) use ($value, $operation): ExpressionData {
            try {
                return $operation($this->member($value, $member)->withoutSafety());
            } catch (UnsupportedException $exception) {
                throw new UnsupportedException("{$exception->getMessage()} The value is of type {$this->name()}: test before that it is not {$member->name()}.");
            }
        }, $this->members);
        $type = CommonType::of($results) ?? throw new UnsupportedException("Unsupported use of a value of type {$this->name()}: the results have no common type.");
        $term = $results[count($results) - 1]->convertTo($type)->term;
        $safe = [$value->safe];
        foreach (array_reverse($this->members, true) as $index => $member) {
            $test = self::isMember($member, $value->term);
            $term = $index === count($results) - 1 ? $term : SmtBuilder::select($test, $results[$index]->convertTo($type)->term, $term);
            $safe[] = SmtBuilder::implies($test, $results[$index]->safe);
        }

        return new ExpressionData($type, $term, SmtBuilder::and(...$safe));
    }

    /**
     * Builds the condition that a value is of some kinds.
     *
     * @param string $term Term of a value of this type.
     * @param list<TypeKindEnum> $kinds Kinds.
     * @return string Boolean SMT term.
     */
    public function isOf(string $term, array $kinds): string
    {
        $matching = array_filter($this->members, static fn (TypeInterface $member): bool => in_array(TypeKindEnum::of($member), $kinds, true));

        return count($matching) === count($this->members) ? SmtBuilder::true() : SmtBuilder::or(...array_values(array_unique(array_map(static fn (TypeInterface $member): string => self::isMember($member, $term), $matching))));
    }

    /** An offset of a value that is no array does not exist; strings and objects have offsets of their own, which are not supported. */
    public function offsetExists(ExpressionData $container, ExpressionData $offset): string
    {
        $this->assertOnlyArraysHaveOffsets();
        $array = $this->array();

        return SmtBuilder::and(self::isMember($array, $container->term), $array->offsetExists($this->member($container, $array), $offset));
    }

    /** @inheritDoc */
    public function offsetValue(ExpressionData $container, ExpressionData $offset): ExpressionData
    {
        $this->assertOnlyArraysHaveOffsets();
        $array = $this->array();

        return $array->offsetValue($this->member($container, $array), $offset);
    }

    /**
     * Returns a value as an array, meaningful where it is one.
     *
     * @param ExpressionData $value Value of this type.
     * @return ExpressionData Array with the same safety.
     * @throws UnsupportedException When it cannot be an array.
     */
    public function asArray(ExpressionData $value): ExpressionData
    {
        return $this->member($value, $this->array());
    }

    /**
     * Returns a value as one of a member type, meaningful where it is.
     *
     * @param ExpressionData $value Value of this type.
     * @param TypeInterface $member Member type.
     * @return ExpressionData Value of the member type with the same safety.
     */
    public function member(ExpressionData $value, TypeInterface $member): ExpressionData
    {
        return new ExpressionData($member, match (true) {
            $member instanceof NullType => SmtBuilder::true(),
            $member === SortEnum::Bool && $this->boolean !== null => SmtBuilder::boolean($this->boolean),
            $member instanceof OpaqueType => $value->term,
            default => self::content($member, $value->term),
        }, $value->safe);
    }

    /**
     * Tests whether a value is of a member type.
     *
     * @param TypeInterface $member Member type.
     * @param string $term Term of a value of this type.
     * @return string Boolean SMT term.
     */
    public static function isMember(TypeInterface $member, string $term): string
    {
        return $member instanceof EnumType
            ? ValueSmt::isEnum($member->model->key, $term)
            : ValueSmt::is(TypeKindEnum::of($member) ?? throw new \LogicException("No member of a union: {$member->name()}."), $term);
    }

    /**
     * Returns the content of a value in the representation of a member type.
     *
     * @param TypeInterface $member Member type other than null.
     * @param string $term Term of a value of this type.
     * @return string Term.
     */
    public static function content(TypeInterface $member, string $term): string
    {
        return $member instanceof EnumType ? SmtBuilder::apply('of.case', $term) : ValueSmt::content(TypeKindEnum::of($member) ?? throw new \LogicException("No member of a union: {$member->name()}."), $term);
    }

    /**
     * Returns the array type whose elements an access to an offset reads.
     *
     * @return ArrayType Member type.
     * @throws UnsupportedException When there is none, or other members have offsets.
     */
    private function array(): ArrayType
    {
        $arrays = array_values(array_filter($this->members, static fn (TypeInterface $member): bool => $member instanceof ArrayType));

        return $arrays[0] ?? throw new UnsupportedException("Unsupported use of {$this->name()} as an array" . ($this->admits(ArrayType::empty()) ? ': arrays nested this deeply are not modelled.' : '.'));
    }

    /**
     * Fails for a value whose offsets may be those of a string or an object.
     *
     * @throws UnsupportedException When it may be one.
     */
    private function assertOnlyArraysHaveOffsets(): void
    {
        if ($this->admits(new ByteStringType()) || $this->admits(new OpaqueType(TypeKindEnum::Object))) {
            throw new UnsupportedException("Unsupported offset of a value of type {$this->name()}: test with is_array() first that it is an array.");
        }
    }

    /**
     * Returns a value as one of fewer member types.
     *
     * @param ExpressionData $value Value of this type.
     * @param list<TypeInterface> $members Member types it may have.
     * @return ExpressionData|null Value of the only member type or of a smaller union; null when there is none.
     */
    private function restricted(ExpressionData $value, array $members): ?ExpressionData
    {
        return match (true) {
            $members === [] => null,
            count($members) === 1 && !$members[0] instanceof OpaqueType => $this->member($value, $members[0]),
            default => new ExpressionData(new self($members, in_array(SortEnum::Bool, $members, true) ? $this->boolean : null), $value->term, $value->safe),
        };
    }

    /**
     * Tells whether a fact shows that a value is not of a member type.
     *
     * @param string $fact Boolean SMT term.
     * @param bool $holds Whether it holds or its negation does.
     * @param TypeInterface $member Member type.
     * @param string $term Term of the value.
     * @return bool True when it does by its form; false does not mean that the value can be of the type.
     */
    private function excludes(string $fact, bool $holds, TypeInterface $member, string $term): bool
    {
        $literals = SmtTerm::literals($fact, $holds);
        $shows = static fn (string $condition, bool $holds): bool => array_filter(SmtTerm::literals($condition, $holds), static fn (array $literal): bool => !in_array($literal, $literals, true)) === [];
        if ($shows(self::isMember($member, $term), false)) {
            return true;
        }
        foreach ($this->members as $other) {
            if (!$other->equals($member) && $shows(self::isMember($other, $term), true)) {
                return true;
            }
        }
        foreach ($literals as [$literal, $truth]) {
            $parts = SmtTerm::parts($literal);
            $isChoice = $parts[0] === ($truth ? 'or' : 'and') && str_contains($literal, $term);
            if ($isChoice && array_filter(array_slice($parts, 1), fn (string $choice): bool => !$this->excludes($choice, $truth, $member, $term)) === []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Lists the types of a single kind that a type is made of.
     *
     * @param TypeInterface $type Any type.
     * @return list<TypeInterface> Types.
     * @throws UnsupportedException When there are none, as for void.
     */
    private static function parts(TypeInterface $type): array
    {
        return match (true) {
            $type instanceof self => $type->members,
            $type instanceof NullableType => [new NullType(), ...self::parts($type->inner)],
            $type instanceof AbstractIntStringType => [SortEnum::Int, new ByteStringType()],
            TypeKindEnum::of($type) !== null => [$type],
            default => throw new UnsupportedException("Unsupported union with {$type->name()}."),
        };
    }

    /**
     * Prepares types as members: arrays may hold anything, and objects are of any class.
     *
     * @param list<TypeInterface> $members Types of a single kind each.
     * @return list<TypeInterface> Members, one per kind and enum.
     */
    private static function generalized(array $members): array
    {
        $general = [];
        foreach ($members as $member) {
            $member = match (true) {
                $member instanceof ArrayType => new ArrayType(self::mixed(self::DEPTH - 1)),
                $member instanceof ObjectType => new OpaqueType(TypeKindEnum::Object),
                default => $member,
            };
            $general[$member instanceof EnumType ? $member->model->key : '#' . (TypeKindEnum::of($member)->value ?? '')] ??= $member;
        }
        if (isset($general['#object'])) {
            $general = array_filter($general, static fn (TypeInterface $member): bool => !$member instanceof EnumType);
        }

        return self::ordered(array_values($general));
    }

    /**
     * Orders types by their kinds.
     *
     * @param list<TypeInterface> $members Types of a single kind each.
     * @return list<TypeInterface> The types in a fixed order.
     */
    private static function ordered(array $members): array
    {
        $rank = static fn (TypeInterface $member): array => [array_search(TypeKindEnum::of($member), TypeKindEnum::cases(), true), $member->name()];
        usort($members, static fn (TypeInterface $left, TypeInterface $right): int => $rank($left) <=> $rank($right));

        return $members;
    }
}
