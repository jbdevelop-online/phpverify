<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Builtin;

use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Smt\PhpArraySmt;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\ByteStringType;
use PHPVerify\Analysis\Type\NullType;

/**
 * substr(), whose negative offset and length count from the end of the string.
 */
final readonly class SubstrFunction implements BuiltinFunctionInterface
{
    /** @inheritDoc */
    public function name(): string
    {
        return 'substr';
    }

    /** @inheritDoc */
    public function accepts(int $arguments): bool
    {
        return $arguments === 2 || $arguments === 3;
    }

    /** @inheritDoc */
    public function compile(array $arguments, ExpressionCompiler $compiler): ExpressionData
    {
        $string = $arguments[0]->requireSort(new ByteStringType());
        $offset = $arguments[1]->requireSort(SortEnum::Int);
        $length = isset($arguments[2]) && !$arguments[2]->sort instanceof NullType ? $arguments[2]->requireSort(SortEnum::Int) : null;
        $isNegative = static fn (string $number): string => SmtBuilder::apply('<', $number, '0');
        $term = PhpArraySmt::bind([$string->term, $offset->term, $length->term ?? '0'], static function (string $s, string $o, string $l) use ($length, $isNegative): string {
            $size = SmtBuilder::apply('str.len', $s);
            $fromEnd = SmtBuilder::apply('+', $size, $o);
            $start = SmtBuilder::select($isNegative($o), SmtBuilder::select($isNegative($fromEnd), '0', $fromEnd), $o);
            $rest = SmtBuilder::apply('-', $size, $start);

            return SmtBuilder::apply('str.substr', $s, $start, $length === null ? $rest : SmtBuilder::select($isNegative($l), SmtBuilder::apply('+', $rest, $l), $l));
        });

        return new ExpressionData($string->sort, $term, SmtBuilder::and($string->safe, $offset->safe, $length->safe ?? SmtBuilder::true()));
    }
}
