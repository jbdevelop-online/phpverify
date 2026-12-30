<?php

declare(strict_types=1);

namespace PHPVerify\Runner;

use Phar;
use PhpParser\Error;
use PHPVerify\Contract\Data\ProjectEvidenceData;
use PHPVerify\Contract\FunctionNameResolver;
use PHPVerify\Project\Data\OpenNamesData;
use PHPVerify\Project\Data\ParsedSourceData;
use PHPVerify\Project\DeclarationText;
use PHPVerify\Project\DeclaredClasses;
use PHPVerify\Project\MemoryBudget;
use PHPVerify\Project\MemoryLimitException;
use PHPVerify\Project\ProjectSource;
use PHPVerify\Project\SourceFile;
use PHPVerify\Project\SourceReader;
use PHPVerify\Project\SourceSyntax;
use PHPVerify\Project\SourceText;
use PHPVerify\Project\SubclassIndex;
use PHPVerify\Runner\Data\ConfigurationData;
use PHPVerify\Runner\Data\ProblemData;
use RecursiveIteratorIterator;
use UnexpectedValueException;

/**
 * Searches a project for the functions that files outside a selection declare in its namespaces and for the classes of
 * the selection that they extend, without running any code.
 *
 * The project is the nearest directory from the working directory upwards with a `composer.json`, or else the one of the
 * configuration file. All its files are searched whatever their extension, excluded ones, installed packages and the files
 * in `.phar` archives included, and so is what its `composer.json` loads from elsewhere. Links are followed; `.git`
 * directories are left out.
 */
final readonly class ProjectEvidenceFinder
{
    /** First bytes of a file that can declare a namespace, which PHP allows only as the first statement. */
    private const string START = '~^(?:<\?(?!xml)|#!)~i';

    /**
     * @param SourceReader $reader Parses files.
     * @param MemoryBudget $memory Tells which files are too large to read.
     * @param SourceSyntax $syntax Tells which files PHP cannot load.
     */
    public function __construct(private SourceReader $reader = new SourceReader(), private MemoryBudget $memory = new MemoryBudget(), private SourceSyntax $syntax = new SourceSyntax()) {}

    /**
     * Searches the project around a selection.
     *
     * @param ProjectSource $source Selected files.
     * @param ConfigurationData $configuration Configuration of the run.
     * @param string $workingDirectory Absolute directory that relative paths start from.
     * @return ProjectEvidenceData Functions that may be declared, classes that may be extended, and the first reason why others may be too.
     */
    public function find(ProjectSource $source, ConfigurationData $configuration, string $workingDirectory): ProjectEvidenceData
    {
        $paths = new PathResolver($workingDirectory);
        $open = $source->openNames();
        if ($open->isEmpty()) {
            return new ProjectEvidenceData(subclasses: []);
        }

        $directory = $this->projectDirectory($paths) ?? $configuration->directory;
        if ($directory === null) {
            return new ProjectEvidenceData(gap: 'neither composer.json nor ' . ConfigurationLoader::DEFAULT_FILE . ' marks the project directory', accepted: $configuration->acceptsAssumptions);
        }
        [$roots, $gaps] = $this->roots($directory, $paths);
        $selected = array_column(array_map(static fn (SourceFile $file): array => [(string) realpath($paths->absolute($file->file->path)), $file], $source->files), 1, 0);
        $declared = $visited = $analysed = [];
        $classes = $open->classes === [] ? null : new DeclaredClasses(fn (string $place): ?SourceText => $this->contents($place, $paths), $this->reader);
        foreach ($roots as $root) {
            foreach ($this->files($root, $paths, $visited) as $candidate) {
                $file = $candidate instanceof ProblemData ? null : $selected[(string) realpath($paths->absolute($candidate))] ?? null;
                if ($file?->isSettled === true) {
                    $analysed[$candidate] = true;
                    $classes?->add($candidate, SourceText::of($file->file->source));
                    continue;
                }
                $found = $candidate instanceof ProblemData ? null : $this->search($candidate, $paths, $open, $classes);
                if ($found === null) {
                    $gaps[] = ($candidate instanceof ProblemData ? $candidate->path : $candidate) . ' cannot be read';
                } else {
                    $declared += array_fill_keys($found, $candidate);
                }
            }
        }

        foreach (array_diff_key($selected, $visited) as $file) {
            $gaps[] = "{$file->file->path} is outside the project directory";
        }

        return new ProjectEvidenceData($declared, $gaps[0] ?? null, $configuration->acceptsAssumptions, $gaps === [] && $classes !== null ? (new SubclassIndex($classes))->subclasses($open, $analysed) : []);
    }

    /**
     * Finds the directory of the Composer project containing the working directory.
     *
     * @param PathResolver $paths Paths of the run.
     * @return string|null Directory relative to the working directory, or null without a `composer.json`.
     */
    private function projectDirectory(PathResolver $paths): ?string
    {
        $directory = '.';
        while (!is_file($paths->absolute("{$directory}/composer.json"))) {
            $parent = $directory === '.' ? '..' : "{$directory}/..";
            if ($paths->absolute($parent) === $paths->absolute($directory)) {
                return null;
            }
            $directory = $parent;
        }

        return $directory;
    }

    /**
     * Lists what to search: the project, and the paths outside it that its `composer.json` names.
     *
     * @param string $directory Project directory, relative to the working directory or absolute.
     * @param PathResolver $paths Paths of the run.
     * @return array{non-empty-list<string>, list<string>} Files and directories, and why they may not be all.
     */
    private function roots(string $directory, PathResolver $paths): array
    {
        $file = $paths->absolute("{$directory}/composer.json");
        if (!is_file($file)) {
            return [[$directory], []];
        }
        $composer = is_readable($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (!is_array($composer)) {
            return [[$directory], ['composer.json is not valid']];
        }

        $vendor = $composer['config']['vendor-dir'] ?? 'vendor';
        $vendor = $paths->join($directory, is_string($vendor) ? $vendor : 'vendor');
        $required = array_filter(array_keys([...(array) ($composer['require'] ?? []), ...(array) ($composer['require-dev'] ?? [])]), static fn (int|string $package): bool => str_contains((string) $package, '/'));
        $isInstalled = is_file($paths->absolute("{$vendor}/composer/installed.json"));
        $named = $required !== [] || $isInstalled || is_dir($paths->absolute($vendor)) ? [$vendor] : [];
        $autoload = [$composer['autoload'] ?? [], $composer['autoload-dev'] ?? []];
        array_walk_recursive($autoload, static function (mixed $path) use (&$named, $paths, $directory): void {
            if (is_string($path)) {
                $named[] = $paths->join($directory, $path);
            }
        });
        $project = $paths->absolute($directory) . '/';
        $outside = array_filter($named, static fn (string $path): bool => !str_starts_with($paths->absolute($path) . '/', $project));

        return [[$directory, ...array_values(array_unique($outside))], $required === [] || $isInstalled ? [] : ['the packages composer.json requires are not installed']];
    }

    /**
     * Lists the files below a path in name order.
     *
     * @param string $path File or directory, relative to the working directory or absolute.
     * @param PathResolver $paths Paths of the run.
     * @param array<string, true> $visited Real paths already listed, to which those found are added.
     * @return iterable<string|ProblemData> Files, and paths that cannot be read.
     */
    private function files(string $path, PathResolver $paths, array &$visited): iterable
    {
        $absolute = $paths->absolute($path);
        $identity = realpath($absolute);
        if ($identity === false) {
            yield new ProblemData('Cannot read source.', $path);

            return;
        }
        if (isset($visited[$identity])) {
            return;
        }
        $visited[$identity] = true;
        if (is_file($absolute)) {
            yield $path;
        }
        if (!is_dir($absolute)) {
            return;
        }
        $entries = is_readable($absolute) ? scandir($absolute) : false;
        if ($entries === false) {
            yield new ProblemData('Cannot read directory.', $path);

            return;
        }
        foreach (array_diff($entries, ['.', '..', '.git']) as $entry) {
            if (!is_link("{$absolute}/{$entry}") || file_exists("{$absolute}/{$entry}")) {
                yield from $this->files($paths->join($path, $entry), $paths, $visited);
            }
        }
    }

    /**
     * Lists the functions a file may declare in some namespaces, at any depth and under conditions, and notes the classes it extends.
     *
     * An archive of PHP is a directory of files, besides the code that opens it.
     *
     * @param string $file File, relative to the working directory or absolute.
     * @param PathResolver $paths Paths of the run.
     * @param OpenNamesData $open Names of the selected files.
     * @param DeclaredClasses|null $classes Receives the classes, or null when they do not matter.
     * @return list<string>|null Lower-case fully qualified function names; null when the file cannot be read.
     */
    private function search(string $file, PathResolver $paths, OpenNamesData $open, ?DeclaredClasses $classes): ?array
    {
        $archive = $this->archive($paths->absolute($file));
        if ($archive === null) {
            return $this->searchFile($file, $paths->absolute($file), $open, $classes);
        }
        $functions = $this->declarations($file, SourceText::of($archive->getStub()), $open, $classes);
        foreach (new RecursiveIteratorIterator($archive) as $entry) {
            $found = $this->searchFile($entry->getPathname(), $entry->getPathname(), $open, $classes);
            if ($found === null) {
                return null;
            }
            $functions = [...$functions, ...$found];
        }

        return $functions;
    }

    /**
     * Reads a file again that was searched.
     *
     * @param string $file File, or an archive, whose stub is meant.
     * @param PathResolver $paths Paths of the run.
     * @return SourceText|null Contents, or null when it cannot be read any more.
     */
    private function contents(string $file, PathResolver $paths): ?SourceText
    {
        $path = str_starts_with($file, 'phar://') ? $file : $paths->absolute($file);
        $archive = $this->archive($path);

        return $archive === null ? SourceText::at($path) : SourceText::of($archive->getStub());
    }

    /**
     * Opens an archive of PHP, which runs none of its code.
     *
     * @param string $file File.
     * @return Phar|null Archive, or null for other files and when it cannot be opened as one.
     */
    private function archive(string $file): ?Phar
    {
        if (str_starts_with($file, 'phar://') || !str_ends_with(strtolower($file), '.phar')) {
            return null;
        }
        try {
            return class_exists(Phar::class) ? new Phar($file) : null;
        } catch (UnexpectedValueException) {
            return null;
        }
    }

    /**
     * Searches a file that is no archive.
     *
     * @param string $file Name of the file.
     * @param string $path Path to read it from.
     * @param OpenNamesData $open Names of the selected files.
     * @param DeclaredClasses|null $classes Receives the classes, or null when they do not matter.
     * @return list<string>|null Functions; null when the file cannot be read.
     */
    private function searchFile(string $file, string $path, OpenNamesData $open, ?DeclaredClasses $classes): ?array
    {
        if ($classes === null && is_readable($path) && preg_match(self::START, (string) file_get_contents($path, length: 5)) === 0) {
            return [];
        }
        $text = SourceText::at($path);

        return $text === null ? null : $this->declarations($file, $text, $open, $classes);
    }

    /**
     * Lists the functions a source may declare, and notes its classes.
     *
     * Its text only tells whether it must be parsed. It decides on its own about a source that is too long or can be read in two
     * ways, or that only another version of PHP may load, where every name counts.
     *
     * @param string $file Name of the file.
     * @param SourceText $text Its contents.
     * @param OpenNamesData $open Names of the selected files.
     * @param DeclaredClasses|null $classes Receives the classes, or null when they do not matter.
     * @return list<string>|null Functions; null when they need more memory than there is.
     */
    private function declarations(string $file, SourceText $text, OpenNamesData $open, ?DeclaredClasses $classes): ?array
    {
        $classes?->add($file, $text);
        if ($open->namespaces === [] || preg_match(self::START, $text->part(0, 5)) === 0) {
            return [];
        }
        if (!$this->memory->holds($text->size)) {
            return null;
        }
        $source = $text->part(0, $text->size);
        $declared = new DeclarationText($source);
        if ($declared->functionNamespaces($open) === []) {
            return [];
        }
        $parsed = $text->whole() === null ? null : $this->parsed($source);
        if ($parsed !== null && !$parsed->isAmbiguous) {
            return array_map(strval(...), array_keys(FunctionNameResolver::declaredIn($parsed->nodes)));
        }

        return $this->syntax->mayLoad($source) ? $declared->functions($open) : [];
    }

    /**
     * Parses a source.
     *
     * @param string $source PHP source.
     * @return ParsedSourceData|null Syntax tree, or null when the source is not valid or too large for the memory there is.
     */
    private function parsed(string $source): ?ParsedSourceData
    {
        try {
            return $this->reader->read($source);
        } catch (Error|MemoryLimitException) {
            return null;
        }
    }
}
