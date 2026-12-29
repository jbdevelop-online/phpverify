<?php

declare(strict_types=1);

namespace PHPVerify\Project\Data;

/**
 * The head of a class or trait: its name and the class it extends.
 */
final readonly class ClassHeaderData
{
    /**
     * @param string|null $name Lower-case fully qualified name; null for an anonymous class.
     * @param string|null $parent Lower-case fully qualified name of the class it extends, or null without one.
     * @param bool $isTrait Whether it is a trait.
     */
    public function __construct(public ?string $name, public ?string $parent, public bool $isTrait = false) {}
}
