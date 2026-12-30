<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Builtin;

use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Semantics\FloatSemantics;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Smt\SmtTerm;
use PHPVerify\Analysis\Type\ByteStringType;

/**
 * number_format(): the same text for the same arguments, never empty. Its digits are not modelled.
 */
final readonly class NumberFormatFunction implements BuiltinFunctionInterface
{
    /** @inheritDoc */
    public function name(): string
    {
        return 'number_format';
    }

    /** @inheritDoc */
    public function accepts(int $arguments): bool
    {
        return $arguments >= 1 && $arguments <= 4;
    }

    /** @inheritDoc */
    public function compile(array $arguments, ExpressionCompiler $compiler): ExpressionData
    {
        $number = FloatSemantics::of($arguments[0]);
        $decimals = isset($arguments[1]) ? SmtTerm::integerValue(FloatSemantics::integer($arguments[1])->term) : 0;
        if ($decimals === null || $decimals < 0) {
            throw new UnsupportedException('Unsupported call to number_format(): the number of decimals must be a literal that is not negative.');
        }
        $point = ($arguments[2] ?? new ExpressionData(new ByteStringType(), SmtBuilder::string('.')))->requireSort(new ByteStringType());
        $separator = ($arguments[3] ?? new ExpressionData(new ByteStringType(), SmtBuilder::string(',')))->requireSort(new ByteStringType());
        $text = new ExpressionData(new ByteStringType(), "(approx_format {$number->term} {$decimals} {$point->term} {$separator->term})", SmtBuilder::and($number->safe, $point->safe, $separator->safe));
        $compiler->evaluation()->approximate();
        $compiler->heaps()->assume(SmtBuilder::and($text->sort->domain($text->term, $compiler->integers()), SmtBuilder::apply('<', '0', ByteStringType::length($text->term))));

        return $text;
    }
}
