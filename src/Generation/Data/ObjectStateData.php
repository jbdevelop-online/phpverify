<?php

declare(strict_types=1);

namespace PHPVerify\Generation\Data;

use PHPVerify\Analysis\Type\ObjectType;
use PHPVerify\Generation\Value\ValueInterface;

/**
 * Established state of one object among those reachable from a value.
 */
final readonly class ObjectStateData
{
    /**
     * The properties are named like in the state of the class.
     *
     * @param ObjectType $type Class.
     * @param array<string, ValueInterface> $values Value of each property that holds no object.
     * @param array<string, int> $held Position of the held object among the reachable ones, by property.
     */
    public function __construct(public ObjectType $type, public array $values, public array $held = []) {}
}
