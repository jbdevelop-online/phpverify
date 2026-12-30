<?php

declare(strict_types=1);

namespace PHPVerify\Generation\Data;

use PHPVerify\Verification\Data\ExplorationData;

/**
 * A verified constructor that creates objects of a class.
 */
final readonly class ConstructorData
{
    /**
     * @param ExplorationData $exploration Its paths.
     * @param MaterialData $material Literals and objects for its arguments.
     */
    public function __construct(public ExplorationData $exploration, public MaterialData $material) {}
}
