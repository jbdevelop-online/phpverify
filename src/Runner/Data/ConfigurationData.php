<?php

declare(strict_types=1);

namespace PHPVerify\Runner\Data;

/**
 * Selection of source files, and the place of generated tests, shared by every entry point.
 */
final readonly class ConfigurationData
{
    /**
     * @param list<string> $paths Files and directories to verify, relative to the working directory or absolute.
     * @param list<string> $excludes Paths or patterns left out, relative to the working directory or absolute.
     * @param TestLocationData|null $tests Place of generated tests, or null when none is configured.
     * @param bool $acceptsAssumptions Whether results may rest on documented assumptions about code that could not be searched, which they then name.
     * @param string|null $directory Directory of the configuration file, relative to the working directory or absolute; null without one.
     * @param string|null $cache Directory keeping the answers of the solver between runs, relative to the working directory or absolute; null keeps none.
     */
    public function __construct(
        public array $paths = [],
        public array $excludes = [],
        public ?TestLocationData $tests = null,
        public bool $acceptsAssumptions = false,
        public ?string $directory = null,
        public ?string $cache = null,
    ) {}
}
