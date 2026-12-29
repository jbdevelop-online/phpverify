<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Escape\Data;

use PhpParser\Node;

/**
 * What a destructor, with all code it runs, may do that other code notices.
 */
final readonly class ReleaseEffectsData
{
    /**
     * @param string $class Name of the class-like declaring the destructor, for messages.
     * @param bool $isEmpty Whether the destructor has no code.
     * @param string|null $obstacle Why its effects are not known, as a clause; null when they are.
     * @param array<string, Node> $written First place writing each property, by name, that may be one of another object.
     */
    public function __construct(public string $class, public bool $isEmpty, public ?string $obstacle, public array $written) {}
}
