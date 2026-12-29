<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Escape\Data;

use PhpParser\Node;

/**
 * Code sharing one set of local variables: a function or method with everything in it, or what stands outside of them.
 */
final readonly class CodeUnitData
{
    /**
     * @param list<Node> $nodes Nodes of the unit. In code outside functions, declarations are units of their own.
     * @param string $class Lower-case name of the class-like the unit is a member of, or an empty string.
     * @param bool $isFunction Whether variables of the unit are local.
     * @param array<string, true> $names Lower-case class and function names the unit uses, as keys.
     * @param array<string, true> $members Lower-case names of the properties, methods and functions it accesses, as keys; an empty one when some are computed.
     */
    public function __construct(public array $nodes, public string $class, public bool $isFunction, public array $names, public array $members) {}
}
