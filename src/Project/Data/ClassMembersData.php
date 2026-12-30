<?php

declare(strict_types=1);

namespace PHPVerify\Project\Data;

/**
 * What the declaration of a class or trait shows about its members.
 */
final readonly class ClassMembersData
{
    /**
     * @param ClassHeaderData $header Its head.
     * @param array<string, true> $methods Lower-case names of its methods, as keys.
     * @param array<string, true>|null $properties Names of the properties it declares or its code names, as keys; null when it may touch any that it can access.
     * @param bool $reachesPrivate Whether it may change properties that it cannot access, or have code that PHP runs where an object is read, written or released.
     * @param list<string> $traits Lower-case fully qualified names of the traits it uses.
     * @param array<string, true> $overriding Lower-case names of the methods it must inherit, or PHP does not load it, as keys.
     * @param bool $hasUnlisted Whether it may have abstract methods of interfaces besides those listed.
     */
    public function __construct(public ClassHeaderData $header, public array $methods, public ?array $properties, public bool $reachesPrivate, public array $traits, public array $overriding, public bool $hasUnlisted) {}
}
