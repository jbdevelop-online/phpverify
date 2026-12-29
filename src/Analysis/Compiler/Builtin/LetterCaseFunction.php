<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Builtin;

use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Smt\StringSmt;
use PHPVerify\Analysis\Type\ByteStringType;

/**
 * strtolower() and strtoupper(), which change the ASCII letters only, whatever the locale is (PHP 8.2).
 */
final readonly class LetterCaseFunction implements BuiltinFunctionInterface
{
    /**
     * @param string $name Function name.
     * @param bool $upper Whether it gives capital letters.
     */
    public function __construct(private string $name, private bool $upper) {}

    /**
     * Creates the supported functions.
     *
     * @return list<self> Functions.
     */
    public static function defaults(): array
    {
        return [new self('strtolower', false), new self('strtoupper', true)];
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
        $string = $arguments[0]->requireSort(new ByteStringType());
        $changed = new ExpressionData($string->sort, StringSmt::inCase($string->term, $this->upper), $string->safe);
        $compiler->heaps()->assume(SmtBuilder::apply('=', ByteStringType::length($changed->term), ByteStringType::length($string->term)));

        return $changed;
    }
}
