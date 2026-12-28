<?php

declare(strict_types=1);

namespace PHPVerify;

use Attribute;

/**
 * Declares which changes one method call may make to an object: a relation between the state `\PHPVerify\old()` reads,
 * where the call began, and the state where it returns or throws. It holds for every instance method, whatever its
 * visibility; a constructor is exempt for the object it creates. It may read only private, protected or readonly
 * properties of `$this` that do not hold objects, and must read both states.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final readonly class Transition
{
    public function __construct(public string $expression) {}
}
