<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Builtin;

use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Semantics\Conversion;

/**
 * A function that converts like a cast: intval(), floatval() and its alias doubleval(), strval() and boolval().
 */
final readonly class ConversionFunction implements BuiltinFunctionInterface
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
        return array_map(static fn (string $name): self => new self($name), ['intval', 'floatval', 'doubleval', 'strval', 'boolval']);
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
        $conversion = new Conversion($compiler->evaluation());

        return match ($this->name) {
            'intval' => $conversion->toInt($arguments[0]),
            'floatval', 'doubleval' => $conversion->toFloat($arguments[0]),
            'strval' => $conversion->toString($arguments[0]),
            'boolval' => $arguments[0]->asCondition(),
            default => throw new UnsupportedException("Unsupported conversion {$this->name}()."),
        };
    }
}
