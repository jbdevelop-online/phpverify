<?php

declare(strict_types=1);

namespace PHPVerify\Generation;

use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Semantics\FloatSemantics;
use PHPVerify\Analysis\Smt\SmtTerm;
use PHPVerify\Analysis\Type\ByteStringType;
use PHPVerify\Analysis\Type\EnumType;
use PHPVerify\Analysis\Type\FloatType;
use PHPVerify\Analysis\Type\TypeInterface;
use PHPVerify\Generation\Value\EnumCaseValue;
use PHPVerify\Generation\Value\ScalarValue;
use PHPVerify\Generation\Value\ValueInterface;

/**
 * Reads the value of one constant from the `get-value` answer of a solver.
 *
 * A model is one of possibly many, so a value read from it is a guess until a further query confirms it.
 */
final readonly class ModelReader
{
    /**
     * Reads a constant.
     *
     * @param string $model Answer such as `((v_x (- 3)) (v_s "a"))`.
     * @param string $name Constant name.
     * @param TypeInterface $type Type of the constant.
     * @return ValueInterface|null Value, or null when the answer has none of this type in a known notation.
     */
    public function read(string $model, string $name, TypeInterface $type): ?ValueInterface
    {
        $literal = preg_match('/\(' . preg_quote($name, '/') . '\s+("(?:[^"]|"")*"|\(-\s+\d+\)|\(fp(?:\s+#[bx][0-9a-f]+){3}\)|\(_\s+\S+\s+11\s+53\)|[^\s()"]+)\)/', $model, $match) === 1 ? $match[1] : null;

        return match (true) {
            $literal === null => null,
            $type->equals(SortEnum::Int) => self::scalar(SmtTerm::integerValue($literal)),
            $type->equals(SortEnum::Bool) => self::scalar(['true' => true, 'false' => false][$literal] ?? null),
            $type->equals(new ByteStringType()) => self::scalar(SmtTerm::stringValue($literal)),
            $type instanceof FloatType => self::scalar(FloatSemantics::value($literal)),
            $type instanceof EnumType => self::enumCase($type, SmtTerm::integerValue($literal)),
            default => null,
        };
    }

    /**
     * Wraps a scalar.
     *
     * @param int|float|bool|string|null $value Scalar, or null when it was not readable.
     * @return ScalarValue|null Value, or null.
     */
    private static function scalar(int|float|bool|string|null $value): ?ScalarValue
    {
        return $value === null ? null : new ScalarValue($value);
    }

    /**
     * Finds an enum case by position.
     *
     * @param EnumType $type Enum.
     * @param int|null $position Position, or null when it was not readable.
     * @return EnumCaseValue|null Case, or null.
     */
    private static function enumCase(EnumType $type, ?int $position): ?EnumCaseValue
    {
        $case = array_keys($type->model->cases)[$position ?? -1] ?? null;

        return $case === null ? null : new EnumCaseValue($type, (string) $case);
    }
}
