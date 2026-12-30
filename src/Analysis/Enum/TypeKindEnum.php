<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Enum;

use PHPVerify\Analysis\Type\AbstractIntStringType;
use PHPVerify\Analysis\Type\ArrayType;
use PHPVerify\Analysis\Type\ByteStringType;
use PHPVerify\Analysis\Type\EnumType;
use PHPVerify\Analysis\Type\FloatType;
use PHPVerify\Analysis\Type\NullableType;
use PHPVerify\Analysis\Type\NullType;
use PHPVerify\Analysis\Type\ObjectType;
use PHPVerify\Analysis\Type\OpaqueType;
use PHPVerify\Analysis\Type\TypeInterface;

/**
 * PHP's types of values, by which values of different kinds are never identical.
 */
enum TypeKindEnum: string
{
    case Null = 'null';
    case Bool = 'bool';
    case Int = 'int';
    case Float = 'float';
    case String = 'string';
    case Array = 'array';
    case Object = 'object';
    case Resource = 'resource';

    /**
     * Returns the kind of all values of a type.
     *
     * @param TypeInterface $type Type.
     * @return self|null Kind, or null for a type whose values may be of several kinds or are no PHP values.
     */
    public static function of(TypeInterface $type): ?self
    {
        return match (true) {
            $type instanceof NullType => self::Null,
            $type === SortEnum::Bool => self::Bool,
            $type === SortEnum::Int => self::Int,
            $type instanceof FloatType => self::Float,
            $type instanceof ByteStringType => self::String,
            $type instanceof ArrayType => self::Array,
            $type instanceof ObjectType, $type instanceof EnumType => self::Object,
            $type instanceof OpaqueType => $type->kind,
            default => null,
        };
    }

    /**
     * Returns the kinds a type's values may be of.
     *
     * @param TypeInterface $type Type.
     * @return list<self>|null Kinds, or null when they are not known.
     */
    public static function possible(TypeInterface $type): ?array
    {
        if ($type instanceof NullableType) {
            $inner = self::possible($type->inner);

            return $inner === null ? null : [self::Null, ...$inner];
        }
        $kind = self::of($type);

        return match (true) {
            $kind !== null => [$kind],
            $type instanceof AbstractIntStringType => [self::Int, self::String],
            default => null,
        };
    }

    /**
     * Tells whether PHP calls values of this kind scalar.
     *
     * @return bool True for booleans, numbers and strings.
     */
    public function isScalar(): bool
    {
        return in_array($this, [self::Bool, self::Int, self::Float, self::String], true);
    }
}
