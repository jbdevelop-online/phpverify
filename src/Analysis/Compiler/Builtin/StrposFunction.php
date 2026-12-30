<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Builtin;

use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Enum\TypeKindEnum;
use PHPVerify\Analysis\Smt\PhpArraySmt;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Smt\ValueSmt;
use PHPVerify\Analysis\Type\ByteStringType;
use PHPVerify\Analysis\Type\UnionType;

/**
 * strpos() from the start of the string: the first position, or false.
 */
final readonly class StrposFunction implements BuiltinFunctionInterface
{
    /** @inheritDoc */
    public function name(): string
    {
        return 'strpos';
    }

    /** @inheritDoc */
    public function accepts(int $arguments): bool
    {
        return $arguments === 2;
    }

    /** @inheritDoc */
    public function compile(array $arguments, ExpressionCompiler $compiler): ExpressionData
    {
        [$haystack, $needle] = array_map(static fn (ExpressionData $argument): ExpressionData => $argument->requireSort(new ByteStringType()), $arguments);
        $term = PhpArraySmt::bind([SmtBuilder::apply('str.indexof', $haystack->term, $needle->term, '0')], static fn (string $position): string => SmtBuilder::select(
            SmtBuilder::apply('<', $position, '0'),
            ValueSmt::wrap(TypeKindEnum::Bool, SmtBuilder::false()),
            ValueSmt::wrap(TypeKindEnum::Int, $position),
        ));

        return new ExpressionData(UnionType::of([SortEnum::Int, SortEnum::Bool], false), $term, SmtBuilder::and($haystack->safe, $needle->safe));
    }
}
