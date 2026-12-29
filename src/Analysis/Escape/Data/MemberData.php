<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Escape\Data;

use PhpParser\Node;

/**
 * A declared property, function or method, as far as other code sees it.
 */
final readonly class MemberData
{
    /**
     * @param string $name Lower-case name; that of a property as declared.
     * @param string $class Lower-case name of the declaring class-like, or an empty string.
     * @param Node|null $type Declared type of the property or result.
     * @param list<Node\Param> $parameters Parameters.
     * @param bool $hasUnit Whether all its code is a unit of its own, which is not so inside other functions, for conditional declarations and for property hooks.
     * @param bool $isAbstract Whether it is a method without code.
     */
    public function __construct(public string $name, public string $class, public ?Node $type, public array $parameters = [], public bool $hasUnit = true, public bool $isAbstract = false) {}
}
