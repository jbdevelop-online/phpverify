<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Builtin;

use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Smt\PhpArraySmt;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Smt\StringSmt;
use PHPVerify\Analysis\Type\ArrayType;
use PHPVerify\Analysis\Type\ByteStringType;

/**
 * implode() and its alias join() of a separator and an array whose values have a modelled conversion to string.
 */
final readonly class ImplodeFunction implements BuiltinFunctionInterface
{
    use ArrayArgumentTrait;

    /**
     * @param string $name Function name.
     */
    public function __construct(private string $name = 'implode') {}

    /** @inheritDoc */
    public function name(): string
    {
        return $this->name;
    }

    /** @inheritDoc */
    public function accepts(int $arguments): bool
    {
        return $arguments === 2;
    }

    /** @inheritDoc */
    public function compile(array $arguments, ExpressionCompiler $compiler): ExpressionData
    {
        $separator = $arguments[0]->requireSort(new ByteStringType());
        $array = self::array($arguments[1], $this->name);
        $type = $array->sort instanceof ArrayType ? $array->sort->value : throw new \LogicException('Not an array.');
        $text = new ByteStringType();
        $safe = SmtBuilder::and($separator->safe, $array->safe);
        if ($array->sort->equals(ArrayType::empty())) {
            return new ExpressionData($text, SmtBuilder::string(''), $safe);
        }
        $strings = $type->equals($text) ? $array->term : PhpArraySmt::mapped($array->term, static fn (string $value): string => $type->stringValue($value), $text->smtSort());

        return new ExpressionData($text, StringSmt::joined($separator->term, $strings), $safe);
    }
}
