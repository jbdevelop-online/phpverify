<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Data;

use PhpParser\Node\Expr;
use PHPVerify\Analysis\Heap\CallableEnum;
use PHPVerify\Analysis\Heap\LiteralValue;

/**
 * One way in which code makes PHP call a callable: by calling it, or by giving it to a function, class or method of PHP that does.
 */
final readonly class InvocationData
{
    /**
     * @param Expr|null $callable What is called; null where the source does not show it.
     * @param list<Expr|null>|null $arguments Values it receives in order, an array standing for any of its elements and null for a value that is certainly no object; null where the source does not show them.
     */
    public function __construct(public ?Expr $callable, public ?array $arguments) {}

    /**
     * Classifies what is called.
     *
     * @return CallableEnum Kind of callable.
     */
    public function kind(): CallableEnum
    {
        return $this->callable === null ? CallableEnum::Computed : CallableEnum::of($this->callable, $this->arguments === null ? null : count($this->arguments));
    }

    /**
     * Tells whether the callable may receive an object, or an array holding one.
     *
     * @param list<int> $ignored Positions that do not matter.
     * @return bool False where the values at all other positions certainly are and hold none.
     */
    public function mayPassObject(array $ignored = []): bool
    {
        return $this->arguments === null
            || array_filter(array_diff_key($this->arguments, array_flip($ignored)), static fn (?Expr $argument): bool => $argument !== null && !LiteralValue::matches($argument)) !== [];
    }
}
