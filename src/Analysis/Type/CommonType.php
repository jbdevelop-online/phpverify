<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Type;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Exception\UnsupportedException;

/**
 * Finds one type for values that may take each other's place, as branches of an expression or elements of an array.
 */
final class CommonType
{
    /**
     * Returns the first of the values' types, or of their nullable variants, that accepts every value.
     *
     * @param list<ExpressionData> $values Values.
     * @return TypeInterface|null Common type, or null when there is none.
     */
    public static function of(array $values): ?TypeInterface
    {
        foreach (self::candidates($values) as $candidate) {
            if (array_filter($values, static fn (ExpressionData $value): bool => !$value->convertsTo($candidate)) === []) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Lists the types to try, each value's own before its nullable variant, but the inner type first for a value known not to be null.
     *
     * @param list<ExpressionData> $values Values.
     * @return list<TypeInterface> Candidate types.
     */
    private static function candidates(array $values): array
    {
        $candidates = [];
        foreach ($values as $value) {
            $type = $value->sort;
            if ($value->present && $type instanceof NullableType) {
                $candidates[] = $type->inner;
            }
            $candidates[] = $type;
            if ($type instanceof ArrayType) {
                $candidates[] = $type->withoutFields();
            }
            if (!$type instanceof NullType && !$type instanceof NullableType && !$type instanceof UnionType) {
                $candidates[] = new NullableType($type instanceof ArrayType ? $type->withoutFields() : $type);
            }
        }
        try {
            $candidates[] = UnionType::of(array_map(static fn (ExpressionData $value): TypeInterface => $value->sort, $values));
        } catch (UnsupportedException) {
            return $candidates;
        }

        return $candidates;
    }
}
