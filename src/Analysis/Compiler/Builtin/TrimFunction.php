<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Builtin;

use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Smt\StringSmt;
use PHPVerify\Analysis\Type\ByteStringType;

/**
 * trim(), ltrim() and rtrim() of the characters PHP removes by default.
 */
final readonly class TrimFunction implements BuiltinFunctionInterface
{
    /**
     * @param string $name Function name.
     * @param bool $start Whether it removes characters at the start.
     * @param bool $end Whether it removes characters at the end.
     */
    public function __construct(private string $name, private bool $start, private bool $end) {}

    /**
     * Creates the supported functions.
     *
     * @return list<self> Functions and their alias.
     */
    public static function defaults(): array
    {
        return [new self('trim', true, true), new self('ltrim', true, false), new self('rtrim', false, true), new self('chop', false, true)];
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

        return new ExpressionData($string->sort, StringSmt::trimmed($string->term, $this->start, $this->end), $string->safe);
    }
}
