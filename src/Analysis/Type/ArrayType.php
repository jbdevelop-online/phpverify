<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Type;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Semantics\IntegerSemanticsInterface;
use PHPVerify\Analysis\Smt\PhpArraySmt;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Smt\SmtTerm;

/**
 * PHP array whose values all have one type: an ordered map from int and string keys, as PhpArraySmt models it.
 *
 * Lists and maps share this type; `list<T>` and key types are refinements of a declaration, not of the type,
 * because writes can change them. Keys are converted as PHP converts them: ints stay ints and canonical decimal
 * strings become ints; other key types are not supported. The empty array literal has the element type never,
 * so its first stored element decides the element type.
 */
final readonly class ArrayType implements TypeInterface, OffsetReadableInterface, OffsetWritableInterface
{
    /**
     * @param TypeInterface $value Type of every value.
     * @param array<int|string, TypeInterface> $fields Types of the values of some keys, where they are narrower.
     * @param array<int|string, true> $optional Those of these keys that need not exist.
     */
    public function __construct(public TypeInterface $value, public array $fields = [], private array $optional = []) {}

    /**
     * Returns the type of the empty array literal.
     *
     * @return self Array of never.
     */
    public static function empty(): self
    {
        return new self(new NeverType());
    }

    /**
     * Builds the array a literal creates, whose size grows only with the number of its items.
     *
     * @param list<array{ExpressionData|null, ExpressionData}> $items Key, or null for the next free one, and value of each item in order.
     * @return ExpressionData|null Array of this type, or null when a key is no literal or an item finds no free key.
     */
    public function literalOfItems(array $items): ?ExpressionData
    {
        $values = $fields = [];
        $next = null;
        foreach ($items as [$offset, $value]) {
            $key = $offset === null ? ($next ?? 0) : self::literalOf($offset);
            if ($key === null || ($offset === null && isset($values[$key]))) {
                return null;
            }
            $values[$key] = $value->convertTo($this->value);
            $fields[$key] = $value->sort;
            $next = is_int($key) ? max($next ?? PHP_INT_MIN, $key === PHP_INT_MAX ? $key : $key + 1) : $next;
        }
        $entries = array_map(static fn (int|string $key, ExpressionData $value): array => [self::literal($key), $value->term], array_keys($values), $values);
        $safe = SmtBuilder::and(...array_merge(...array_map(static fn (array $item): array => [$item[0]->safe ?? SmtBuilder::true(), $item[1]->safe], $items)));

        return new ExpressionData($this->withFields($fields, []), PhpArraySmt::literal($entries, $this->value->smtSort(), $next ?? PHP_INT_MIN), $safe);
    }

    /** @inheritDoc */
    public function name(): string
    {
        return "array<{$this->value->name()}>";
    }

    /** @inheritDoc */
    public function smtSort(): string
    {
        return PhpArraySmt::sort($this->value->smtSort());
    }

    /** @inheritDoc */
    public function equals(TypeInterface $other): bool
    {
        return $other instanceof self && $this->value->equals($other->value) && $this->hasFieldsOf($other) && $other->hasFieldsOf($this);
    }

    /**
     * Returns the type of the same arrays without what is known of single keys.
     *
     * @return self Array type.
     */
    public function withoutFields(): self
    {
        return $this->fields === [] ? $this : new self($this->value);
    }

    /**
     * Returns the type of the same arrays with what is known of single keys.
     *
     * @param array<int|string, TypeInterface> $fields Types of the values of some keys.
     * @param array<int|string, true> $optional Those of these keys that need not exist.
     * @return self Array type.
     */
    public function withFields(array $fields, array $optional): self
    {
        return new self($this->value, $fields, $optional);
    }

    /**
     * Builds the condition that an array has only some keys, each with a value of its type.
     *
     * It has no others where it has as many elements as keys of these, since its keys are distinct.
     *
     * @param string $term Array term.
     * @param array<int|string, TypeInterface> $fields Types of the values of the keys it may have.
     * @param array<int|string, TypeInterface> $required Those it has.
     * @return string Boolean SMT term.
     */
    public function hasShape(string $term, array $fields, array $required): string
    {
        $exists = static fn (int|string $key): string => PhpArraySmt::has($term, self::literal($key));
        $optional = array_diff_key($fields, $required);

        return SmtBuilder::and(
            ...array_map($exists, array_keys($required)),
            ...array_map(fn (int|string $key, TypeInterface $type): string => $this->hasField($term, $key, $type, true), array_keys($optional), $optional),
            ...[SmtBuilder::apply('=', PhpArraySmt::count($term), SmtBuilder::apply('+', (string) count($required), '0', ...array_map(static fn (int|string $key): string => SmtBuilder::select($exists($key), '1', '0'), array_keys($optional))))],
        );
    }

    /**
     * Tells whether all that another type knows of single keys is known here.
     *
     * @param self $other Array type.
     * @return bool True when this type has its fields.
     */
    private function hasFieldsOf(self $other): bool
    {
        return array_filter($other->fields, fn (TypeInterface $type, int|string $key): bool => !isset($this->fields[$key]) || !$this->fields[$key]->equals($type) || isset($this->optional[$key]) !== isset($other->optional[$key]), ARRAY_FILTER_USE_BOTH) === [];
    }

    /**
     * Returns an array of this type as one of another type, checking by a safety condition what the types do not show.
     *
     * @param ExpressionData $array Array of this type.
     * @param self $type Type with the same values or more general ones.
     * @return ExpressionData Array of that type, safe where it has the fields.
     * @throws UnsupportedException When the values do not convert.
     */
    public function assigned(ExpressionData $array, self $type): ExpressionData
    {
        if ($array->convertsTo($type)) {
            return $array->convertTo($type);
        }
        $general = $array->convertTo($type->withoutFields());

        return new ExpressionData($type, $general->term, SmtBuilder::and($general->safe, $type->haveFieldsOf($general->term, $type)));
    }

    /**
     * Builds the condition that an array of this type's values has the fields of a type.
     *
     * @param string $term Array term.
     * @param self $type Array type.
     * @return string Boolean SMT term.
     */
    public function haveFieldsOf(string $term, self $type): string
    {
        return SmtBuilder::and(...array_map(fn (int|string $key, TypeInterface $field): string => $this->hasField($term, $key, $field, isset($type->optional[$key])), array_keys($type->fields), $type->fields));
    }

    /**
     * Tells whether the arrays of this type have the fields of another type.
     *
     * @param self $other Array type.
     * @return bool True when each of its fields is known here with a type whose values it admits.
     */
    private function satisfiesFieldsOf(self $other): bool
    {
        return array_filter($other->fields, fn (TypeInterface $type, int|string $key): bool => !isset($this->fields[$key]) || !(new ExpressionData($this->fields[$key], 'v'))->convertsTo($type) || (isset($this->optional[$key]) && !isset($other->optional[$key])), ARRAY_FILTER_USE_BOTH) === [];
    }

    /** @inheritDoc */
    public function domain(string $term, IntegerSemanticsInterface $integers): string
    {
        return SmtBuilder::and(PhpArraySmt::wellFormed($term, fn (string $value): string => $this->value->domain($value, $integers)), $this->haveFieldsOf($term, $this));
    }

    /**
     * Builds the condition that an array has a value of a type for a key, or none if the key is optional.
     *
     * @param string $term Array term.
     * @param int|string $key Key.
     * @param TypeInterface $type Type of the value.
     * @param bool $isOptional Whether the key need not exist.
     * @return string Boolean SMT term.
     */
    public function hasField(string $term, int|string $key, TypeInterface $type, bool $isOptional = false): string
    {
        $exists = PhpArraySmt::has($term, self::literal($key));
        $isOfType = Refinement::test(new ExpressionData($this->value, PhpArraySmt::get($term, self::literal($key))), $type);

        return $isOptional ? SmtBuilder::implies($exists, $isOfType) : SmtBuilder::and($exists, $isOfType);
    }

    /** @inheritDoc */
    public function nullness(string $term): string
    {
        return SmtBuilder::false();
    }

    /** @inheritDoc */
    public function withoutNull(ExpressionData $value): ExpressionData
    {
        return $value->requireSort($this);
    }

    /**
     * The empty array is falsy.
     *
     * @inheritDoc
     */
    public function falsy(string $term): string
    {
        return SmtBuilder::apply('=', PhpArraySmt::count($term), '0');
    }

    /**
     * PHP converts an array to "Array" with a warning, which is not supported.
     *
     * @inheritDoc
     */
    public function stringValue(string $term): string
    {
        throw new UnsupportedException('Unsupported conversion of an array to a string.');
    }

    /** @inheritDoc */
    public function identical(string $left, string $right): string
    {
        if (FloatType::isPartOf($this->value)) {
            throw new UnsupportedException('Unsupported comparison of arrays that may hold floats: NAN makes it depend on whether PHP has copied the array.');
        }

        return PhpArraySmt::identical($left, $right, fn (string $l, string $r): string => $this->value->identical($l, $r));
    }

    /**
     * Accepts arrays of this type and the empty array literal.
     *
     * @inheritDoc
     */
    public function accept(ExpressionData $value): ExpressionData
    {
        return match (true) {
            $value->sort->equals($this) => $value,
            $value->sort->equals(self::empty()) && $this->fields === [] => new ExpressionData($this, PhpArraySmt::emptyAs($value->term, $this->value->smtSort()), $value->safe),
            $value->sort instanceof self && $value->sort->satisfiesFieldsOf($this) && (new ExpressionData($value->sort->value, 'v'))->convertsTo($this->value) => new ExpressionData($this, $this->converted($value, $value->sort->value), $value->safe),
            default => $value->requireSort($this),
        };
    }

    /**
     * Represents the values of an array in the value type of this type.
     *
     * @param ExpressionData $array Array.
     * @param TypeInterface $from Type of its values.
     * @return string Array term.
     */
    private function converted(ExpressionData $array, TypeInterface $from): string
    {
        return $from->smtSort() === $this->value->smtSort()
            ? $array->term
            : PhpArraySmt::mapped($array->term, fn (string $value): string => (new ExpressionData($from, $value))->convertTo($this->value)->term, $this->value->smtSort());
    }

    /**
     * Returns the type of the arrays that writing an element to one of this type gives.
     *
     * @param ExpressionData $element Element.
     * @param ExpressionData|null $offset Key; null when it is appended.
     * @return self Type holding the element beside the other values.
     */
    private function holding(ExpressionData $element, ?ExpressionData $offset): self
    {
        $value = match (true) {
            $this->value instanceof NeverType => $element->sort,
            $element->convertsTo($this->value) => $this->value,
            default => UnionType::of([$this->value, $element->sort]),
        };
        $key = $offset === null ? null : self::literalOf($offset);

        return new self($value, match (true) {
            $offset === null => $this->fields,
            $key === null => [],
            default => [$key => $element->sort] + $this->fields,
        }, $key === null ? $this->optional : array_diff_key($this->optional, [$key => true]));
    }

    /**
     * Returns the key a literal offset denotes.
     *
     * @param ExpressionData $offset Offset.
     * @return int|string|null Key as PHP stores it, or null when the offset is no literal.
     */
    public static function literalOf(ExpressionData $offset): int|string|null
    {
        $value = match (true) {
            $offset->sort === SortEnum::Int => SmtTerm::integerValue($offset->term),
            $offset->sort instanceof ByteStringType => SmtTerm::stringValue($offset->term),
            default => null,
        };

        return $value === null ? null : array_key_first([$value => true]);
    }

    /**
     * Returns the term of a key.
     *
     * @param int|string $key Key as PHP stores it.
     * @return string SMT term.
     */
    private static function literal(int|string $key): string
    {
        return is_int($key) ? PhpArraySmt::intKey(SmtBuilder::integer($key)) : PhpArraySmt::plainStringKey(SmtBuilder::string($key));
    }

    /** @inheritDoc */
    public function offsetExists(ExpressionData $container, ExpressionData $offset): string
    {
        return PhpArraySmt::has($container->requireSort($this)->term, self::key($offset));
    }

    /** @inheritDoc */
    public function offsetValue(ExpressionData $container, ExpressionData $offset): ExpressionData
    {
        $array = $container->requireSort($this);

        $value = new ExpressionData($this->value, PhpArraySmt::get($array->term, self::key($offset)), SmtBuilder::and($array->safe, $offset->safe));
        $field = $this->fields[self::literalOf($offset) ?? ''] ?? null;

        return $field === null ? $value : Refinement::as($value, $field);
    }

    /**
     * Stores an element of this array's value type, or the first element of the empty array literal.
     *
     * An append is safe unless the next free element is PHP_INT_MAX and already used, where PHP warns.
     *
     * @inheritDoc
     */
    public function writeOffset(ExpressionData $container, ?ExpressionData $offset, ExpressionData $element): ExpressionData
    {
        $type = $this->holding($element, $offset);
        $array = $type->withoutFields()->accept($container->requireSort($this));
        $stored = $element->convertTo($type->value);
        $valueSort = $type->value->smtSort();

        if ($offset === null) {
            $appended = PhpArraySmt::bind([$array->term, $stored->term], static fn (string $a, string $v): string => PhpArraySmt::insert($a, PhpArraySmt::appendKey($a), $v, $valueSort));
            $free = PhpArraySmt::bind([$array->term], static fn (string $a): string => SmtBuilder::not(PhpArraySmt::has($a, PhpArraySmt::appendKey($a))));

            return new ExpressionData($type, $appended, SmtBuilder::and($array->safe, $stored->safe, $free));
        }

        return new ExpressionData($type, PhpArraySmt::put($array->term, self::key($offset), $stored->term, $valueSort), SmtBuilder::and($array->safe, $offset->safe, $stored->safe));
    }

    /** @inheritDoc */
    public function unsetOffset(ExpressionData $container, ExpressionData $offset): ExpressionData
    {
        $array = $container->requireSort($this);

        return new ExpressionData($this->withoutFields(), PhpArraySmt::delete($array->term, self::key($offset), $this->value->smtSort()), SmtBuilder::and($array->safe, $offset->safe));
    }

    /**
     * Converts an offset to the key PHP uses.
     *
     * @param ExpressionData $offset Offset value.
     * @return string Key SMT term.
     * @throws UnsupportedException For offsets other than ints, strings and int|string values.
     */
    public static function key(ExpressionData $offset): string
    {
        return match (true) {
            self::literalOf($offset) !== null => self::literal(self::literalOf($offset)),
            $offset->sort->equals(SortEnum::Int) => PhpArraySmt::intKey($offset->term),
            $offset->sort->equals(new ByteStringType()) => PhpArraySmt::stringKey($offset->term),
            $offset->sort instanceof AbstractIntStringType => $offset->sort->arrayKey($offset->term),
            $offset->sort instanceof UnionType && $offset->convertsTo(new IntStringType()) => self::key($offset->convertTo(new IntStringType())),
            default => throw new UnsupportedException("Unsupported array key of type {$offset->sort->name()}."),
        };
    }
}
