<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Builtin;

use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Smt\PhpArraySmt;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\ArrayType;
use PHPVerify\Analysis\Type\ValueIdentity;

/**
 * in_array() with the literal true as third argument, which compares with ===.
 */
final readonly class InArrayFunction implements BuiltinFunctionInterface
{
    use ArrayArgumentTrait;

    /** @inheritDoc */
    public function name(): string
    {
        return 'in_array';
    }

    /** @inheritDoc */
    public function accepts(int $arguments): bool
    {
        return $arguments === 2 || $arguments === 3;
    }

    /** @inheritDoc */
    public function compile(array $arguments, ExpressionCompiler $compiler): ExpressionData
    {
        if (($arguments[2] ?? null)?->term !== SmtBuilder::true()) {
            throw new UnsupportedException('Unsupported loose in_array(): pass true as third argument to compare with ===.');
        }
        [$needle, $array] = [$arguments[0], self::array($arguments[1], 'in_array')];
        $type = $array->sort instanceof ArrayType ? $array->sort->value : throw new \LogicException('Not an array.');
        $found = $array->sort->equals(ArrayType::empty())
            ? SmtBuilder::false()
            : PhpArraySmt::someValue($array->term, static fn (string $value): string => ValueIdentity::of($needle->withoutSafety(), new ExpressionData($type, $value)));

        return new ExpressionData(SortEnum::Bool, $found, SmtBuilder::and($needle->safe, $array->safe));
    }
}
