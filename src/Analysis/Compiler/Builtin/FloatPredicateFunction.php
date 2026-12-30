<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Builtin;

use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Semantics\FloatSemantics;
use PHPVerify\Analysis\Smt\SmtBuilder;

/**
 * is_nan(), is_infinite() and is_finite().
 */
final readonly class FloatPredicateFunction implements BuiltinFunctionInterface
{
    /**
     * @param string $name Function name.
     */
    public function __construct(private string $name) {}

    /**
     * Creates the supported functions.
     *
     * @return list<self> Functions.
     */
    public static function defaults(): array
    {
        return [new self('is_nan'), new self('is_infinite'), new self('is_finite')];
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
        $value = FloatSemantics::of($arguments[0]);
        $isNan = SmtBuilder::apply('fp.isNaN', $value->term);
        $isInfinite = SmtBuilder::apply('fp.isInfinite', $value->term);

        return new ExpressionData(SortEnum::Bool, match ($this->name) {
            'is_nan' => $isNan,
            'is_infinite' => $isInfinite,
            default => SmtBuilder::not(SmtBuilder::or($isNan, $isInfinite)),
        }, $value->safe);
    }
}
