<?php

declare(strict_types=1);

namespace PHPVerify\Project\Data;

use PHPVerify\Analysis\Heap\Data\SourceFactsData;

/**
 * What other files must know about a file, which is all that remains of one no contract depends on.
 */
final readonly class SourceSummaryData
{
    /**
     * @param bool $declaresContracts Whether some attribute of this package is in the file.
     * @param bool $declaresDestructor Whether the file has a destructor that is not empty, which may run wherever an object is released.
     * @param array<string, true> $functions Lower-case fully qualified names of the functions declared anywhere in the file, as keys.
     * @param array<string, true> $classes Those of the classes, interfaces, traits and enums.
     * @param array<string, true> $constants Those of the constants outside classes.
     * @param array<string, true> $parents Lower-case fully qualified names of what its classes extend, implement and use, as keys.
     * @param SourceFactsData $facts What judging any code of the source requires.
     */
    public function __construct(
        public bool $declaresContracts,
        public bool $declaresDestructor,
        public array $functions,
        public array $classes,
        public array $constants,
        public array $parents,
        public SourceFactsData $facts,
    ) {}

    /**
     * Tells whether results depend on the code in the bodies of the file, and not only on what it declares.
     *
     * @return bool True for contracts and destructors.
     */
    public function hasRelevantCode(): bool
    {
        return $this->declaresContracts || $this->declaresDestructor;
    }
}
