<?php

declare(strict_types=1);

namespace PHPVerify\Verification;

use PHPVerify\Analysis\Data\ClassModelData;
use PHPVerify\Analysis\Heap\ClassTrustInterface;

/**
 * Assumes every object well-formed: valid only where all objects considered are built by verified constructors and
 * changed by verified methods, whoever else could change others.
 */
final readonly class BuiltObjectTrust implements ClassTrustInterface
{
    /** @inheritDoc */
    public function trusts(ClassModelData $class): bool
    {
        return true;
    }
}
