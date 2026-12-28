<?php

declare(strict_types=1);

namespace PHPVerify\Generation\Data;

use PhpParser\Node\Expr;
use PHPVerify\Analysis\Type\TypeInterface;
use PHPVerify\Verification\Data\ExplorationData;

/**
 * An expression that observes state after a call, and the exploration of code that makes the call and returns it.
 */
final readonly class ProbeData
{
    /**
     * @param Expr $expression Expression over the parameters, `$this` for the object the method was called on and `$result` for the returned or created one.
     * @param TypeInterface $type Its type.
     * @param ExplorationData $exploration Paths returning its value.
     */
    public function __construct(public Expr $expression, public TypeInterface $type, public ExplorationData $exploration) {}
}
