<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Builtin;

use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Semantics\KindTest;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Smt\StringSmt;
use PHPVerify\Analysis\Type\AbstractIntStringType;
use PHPVerify\Analysis\Type\ByteStringType;
use PHPVerify\Analysis\Type\NullableType;
use PHPVerify\Analysis\Enum\TypeKindEnum;
use PHPVerify\Analysis\Type\UnionType;

/**
 * is_numeric(): true for ints, floats and strings that denote one, with white space around it.
 */
final readonly class IsNumericFunction implements BuiltinFunctionInterface
{
    /** @inheritDoc */
    public function name(): string
    {
        return 'is_numeric';
    }

    /** @inheritDoc */
    public function accepts(int $arguments): bool
    {
        return $arguments === 1;
    }

    /** @inheritDoc */
    public function compile(array $arguments, ExpressionCompiler $compiler): ExpressionData
    {
        [$value] = $arguments;
        $isNumber = KindTest::of($value, [TypeKindEnum::Int, TypeKindEnum::Float]);
        $string = $this->string($value);
        $isNumeric = $string === null ? SmtBuilder::false() : SmtBuilder::and(KindTest::of($value, [TypeKindEnum::String]), StringSmt::isNumeric($string));

        return new ExpressionData(SortEnum::Bool, SmtBuilder::or($isNumber, $isNumeric), $value->safe);
    }

    /**
     * Returns the string a value is, where it is one.
     *
     * @param ExpressionData $value Value.
     * @return string|null String term, or null when it is never a string.
     */
    private function string(ExpressionData $value): ?string
    {
        $type = $value->sort;

        return match (true) {
            $type instanceof ByteStringType => $value->term,
            $type instanceof AbstractIntStringType => $type->alternatives($value)[1]->term,
            $type instanceof NullableType => $this->string($type->withoutNull($value)),
            $type instanceof UnionType && $type->admits(new ByteStringType()) => $type->member($value, new ByteStringType())->term,
            default => null,
        };
    }
}
