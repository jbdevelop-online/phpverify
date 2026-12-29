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
     * @param array<string, true>|null $properties Names of the properties it declares or its code names, as keys; null when it may touch any.
     * @param list<string> $traits Lower-case fully qualified names of the traits it uses.
     */
    public function __construct(public ClassHeaderData $header, public array $methods, public ?array $properties, public array $traits) {}
}
