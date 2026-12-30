<?php

declare(strict_types=1);

namespace PHPVerify\Contract\Data;

/**
 * What a class that is not analysed declares and may touch, as far as this matters to a class it may extend.
 */
final readonly class ClassOutlineData
{
    /**
     * @param string|null $name Lower-case fully qualified name; null for an anonymous class.
     * @param string $reason Why it may be a subclass, as a clause.
     * @param array<string, true>|null $methods Lower-case names of the methods it has besides inherited ones, as keys; null when it may have any.
     * @param array<string, true>|null $properties Names of the properties it declares or its code names, as keys; null when it may touch any that it can access.
     * @param bool $reachesPrivate Whether it may change properties that it cannot access, or have code that PHP runs where an object is read, written or released.
     * @param string $file File declaring it.
     * @param array<string, true> $overriding Lower-case names of the methods the class it extends must have, or PHP does not load it, as keys.
     * @param bool $hasUnlisted Whether it may have abstract methods of interfaces besides those listed.
     */
    public function __construct(public ?string $name, public string $reason, public ?array $methods = null, public ?array $properties = null, public bool $reachesPrivate = true, public string $file = '', public array $overriding = [], public bool $hasUnlisted = true) {}
}
