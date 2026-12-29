<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Heap\Data;

/**
 * What the scanners for code that changes objects must know about all files of a source to judge one of them.
 */
final readonly class SourceFactsData
{
    /**
     * @param array<string, true>|null $classes Lower-case names of the declared classes as keys; null when an alias may give one any other name.
     * @param bool $providesDatabase Whether the source may use a database driver that fetches rows into classes.
     * @param bool $providesReflection Whether the source may use reflection.
     * @param bool $writesInClosures Whether some closure writes a property.
     * @param bool $makesUnresolvedClosures Whether the source makes closures of callables it does not name.
     * @param bool $declaresCallingFunction Whether the source declares a function named like one of PHP that calls a callable.
     */
    public function __construct(
        public ?array $classes = [],
        public bool $providesDatabase = false,
        public bool $providesReflection = false,
        public bool $writesInClosures = false,
        public bool $makesUnresolvedClosures = false,
        public bool $declaresCallingFunction = false,
    ) {}

    /**
     * Combines the facts of files.
     *
     * @param iterable<self> $files Facts of each file.
     * @return self Facts of all of them.
     */
    public static function merged(iterable $files): self
    {
        $classes = [];
        $database = $reflection = $writes = $unresolved = $calling = false;
        foreach ($files as $file) {
            $classes = $classes === null || $file->classes === null ? null : $classes + $file->classes;
            $database = $database || $file->providesDatabase;
            $reflection = $reflection || $file->providesReflection;
            $writes = $writes || $file->writesInClosures;
            $unresolved = $unresolved || $file->makesUnresolvedClosures;
            $calling = $calling || $file->declaresCallingFunction;
        }

        return new self($classes, $database, $reflection, $writes, $unresolved, $calling);
    }
}
