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
     * @param \Closure(): list<Node> $nodes Reads the nodes of the unit.
     * @param string $class Lower-case name of the class-like the unit is a member of, or an empty string.
     * @param bool $isFunction Whether variables of the unit are local.
     * @param array<string, true> $names Lower-case class and function names the unit uses, as keys.
     * @param array<string, true> $members Lower-case names of the properties, methods and functions it accesses, as keys; an empty one when some are computed.
     * @param string $function Lower-case name of the function, fully qualified, or method that the unit is, or an empty string.
     */
    public function __construct(private \Closure $nodes, public string $class, public bool $isFunction, public array $names, public array $members, public string $function = '') {}

    /**
     * Returns the code, which may be read again each time.
     *
     * @return list<Node> Nodes of the unit. In code outside functions, declarations are units of their own.
     */
    public function nodes(): array
    {
        return ($this->nodes)();
    }
}
