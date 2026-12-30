<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Builtin;

use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Smt\PhpArraySmt;
use PHPVerify\Analysis\Type\ArrayType;
use PHPVerify\Analysis\Type\IntStringType;

/**
 * array_keys() and array_values() of a whole array, which give lists.
 */
final readonly class ArrayColumnFunction implements BuiltinFunctionInterface
{
    use ArrayArgumentTrait;

    /**
     * @param string $name Function name.
     * @param bool $keys Whether it lists the keys rather than the values.
     */
    public function __construct(private string $name, private bool $keys) {}

    /**
     * Creates the supported functions.
     *
     * @return list<self> Functions.
     */
    public static function defaults(): array
    {
        return [new self('array_keys', true), new self('array_values', false)];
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
        $array = self::array($arguments[0], $this->name());
        if ($array->sort->equals(ArrayType::empty())) {
            return $array;
        }
        $type = $this->keys ? new IntStringType() : ($array->sort instanceof ArrayType ? $array->sort->value : throw new \LogicException('Expected an array.'));

        return new ExpressionData(new ArrayType($type), PhpArraySmt::listed($array->term, $this->keys, $type->smtSort()), $array->safe);
    }
}
