<?php

declare(strict_types=1);

namespace PHPVerify\Generation\Data;

use PhpParser\Node\Expr;
use PHPVerify\Generation\Value\ValueInterface;

/**
 * Value an expression is established to have after a call.
 */
final readonly class ObservedValueData
{
    /**
     * @param Expr $expression Expression as in {@see ProbeData}.
     * @param ValueInterface $value Its value.
     */
    public function __construct(public Expr $expression, public ValueInterface $value) {}
}
