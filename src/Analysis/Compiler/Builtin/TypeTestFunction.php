<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Builtin;

use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Enum\TypeKindEnum;
use PHPVerify\Analysis\Semantics\KindTest;

/**
 * A test of the type of a value, such as is_int().
 */
final readonly class TypeTestFunction implements BuiltinFunctionInterface
{
    /**
     * @param string $name Function name.
     * @param list<TypeKindEnum> $kinds Kinds of values for which it returns true.
     */
    public function __construct(private string $name, private array $kinds) {}

    /**
     * Creates the supported tests.
     *
     * @return list<self> Tests and their aliases.
     */
    public static function defaults(): array
    {
        $tests = [
            'is_null' => [TypeKindEnum::Null],
            'is_bool' => [TypeKindEnum::Bool],
            'is_int' => [TypeKindEnum::Int],
            'is_integer' => [TypeKindEnum::Int],
            'is_long' => [TypeKindEnum::Int],
            'is_float' => [TypeKindEnum::Float],
            'is_double' => [TypeKindEnum::Float],
            'is_string' => [TypeKindEnum::String],
            'is_array' => [TypeKindEnum::Array],
            'is_object' => [TypeKindEnum::Object],
            'is_scalar' => array_values(array_filter(TypeKindEnum::cases(), static fn (TypeKindEnum $kind): bool => $kind->isScalar())),
        ];

        return array_map(static fn (string $name, array $kinds): self => new self($name, $kinds), array_keys($tests), $tests);
    }

    /** @inheritDoc */
    public function name(): string
    {
        return $this->name;
    }

    /** @inheritDoc */
    public function accepts(int $arguments): bool
    {
        return $arguments === 1;
    }

    /** @inheritDoc */
    public function compile(array $arguments, ExpressionCompiler $compiler): ExpressionData
    {
        return new ExpressionData(SortEnum::Bool, KindTest::of($arguments[0], $this->kinds), $arguments[0]->safe);
    }
}
