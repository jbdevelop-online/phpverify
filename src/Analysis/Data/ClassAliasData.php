<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Data;

/**
 * Another name that code may give a class.
 */
final readonly class ClassAliasData
{
    /**
     * @param string|null $class Lower-case fully qualified name of the class; null where the code does not name it, so that it may be any.
     */
    public function __construct(public ?string $class) {}
}
