<?php

declare(strict_types=1);

namespace PHPVerify\Runner;

use Phar;
use PhpParser\Error;
use PHPVerify\Contract\ClassHierarchy;
use PHPVerify\Contract\Data\ProjectEvidenceData;
use PHPVerify\Contract\FunctionNameResolver;
use PHPVerify\Project\Data\OpenNamesData;
use PHPVerify\Project\Data\ParsedSourceData;
use PHPVerify\Project\DeclarationText;
use PHPVerify\Project\MemoryBudget;
use PHPVerify\Project\MemoryLimitException;
use PHPVerify\Project\ProjectSource;
use PHPVerify\Project\SourceFile;
use PHPVerify\Project\SourceReader;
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
    /** Bytes of the longest file that is parsed, and of the parts in which longer ones without a namespace are read. */
    private const int LONGEST = 1 << 20;

    /** First bytes of a file that can declare a namespace, which PHP allows only as the first statement. */
    private const string START = '~^(?:<\?(?!xml)|#!)~i';

    /**
     * @param SourceReader $reader Parses files.
     * @param MemoryBudget $memory Tells which files are too large to read.
     */
    public function __construct(private SourceReader $reader = new SourceReader(), private MemoryBudget $memory = new MemoryBudget()) {}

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
            return new ProjectEvidenceData();
        }

        $directory = $this->projectDirectory($paths) ?? $configuration->directory;
        if ($directory === null) {
            return new ProjectEvidenceData(gap: 'neither composer.json nor ' . ConfigurationLoader::DEFAULT_FILE . ' marks the project directory', accepted: $configuration->acceptsAssumptions);
        }
        [$roots, $gaps] = $this->roots($directory, $paths);
        $selected = array_column(array_map(static fn (SourceFile $file): array => [(string) realpath($paths->absolute($file->file->path)), $file], $source->files), 1, 0);
        $declared = $extended = $visited = [];
        foreach ($roots as $root) {
            foreach ($this->files($root, $paths, $visited) as $candidate) {
                $file = $candidate instanceof ProblemData ? null : $selected[(string) realpath($paths->absolute($candidate))] ?? null;
                if ($file?->isSettled === true) {
                    continue;
                }
                $found = $candidate instanceof ProblemData ? null : $this->search($paths->absolute($candidate), $open);
                if ($found === null) {
                    $gaps[] = ($candidate instanceof ProblemData ? $candidate->path : $candidate) . ' cannot be read';
                } else {
                    $declared += array_fill_keys($found[0], $candidate);
                    $extended += array_fill_keys($found[1], $candidate);
                }
            }
        }

        foreach (array_diff_key($selected, $visited) as $file) {
            $gaps[] = "{$file->file->path} is outside the project directory";
        }

        return new ProjectEvidenceData($declared, $gaps[0] ?? null, $configuration->acceptsAssumptions, $extended);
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
     * Lists the functions a file may declare in some namespaces, at any depth and under conditions, and the classes it may extend.
     *
     * An archive of PHP is a directory of files, besides the code that opens it.
     *
     * @param string $file File.
     * @param OpenNamesData $open Names of the selected files.
     * @return array{list<string>, list<string>}|null Lower-case fully qualified function and class names; null when the file cannot be read.
     */
    private function search(string $file, OpenNamesData $open): ?array
    {
        $archive = str_ends_with(strtolower($file), '.phar') ? $this->archive($file) : null;
        if ($archive === null) {
            return $this->searchFile($file, $open);
        }
        [$functions, $classes] = $this->declarations($archive->getStub(), $open);
        foreach (new RecursiveIteratorIterator($archive) as $entry) {
            $found = $this->searchFile($entry->getPathname(), $open);
            if ($found === null) {
                return null;
            }
            $functions = [...$functions, ...$found[0]];
            $classes = [...$classes, ...$found[1]];
        }

        return [$functions, $classes];
    }

    /**
     * Opens an archive of PHP, which runs none of its code.
     *
     * @param string $file File.
     * @return Phar|null Archive, or null when it cannot be opened as one.
     */
    private function archive(string $file): ?Phar
    {
        try {
            return class_exists(Phar::class) ? new Phar($file) : null;
        } catch (UnexpectedValueException) {
            return null;
        }
    }

    /**
     * Lists what a file that is no archive may declare and extend.
     *
     * @param string $file File.
     * @param OpenNamesData $open Names of the selected files.
     * @return array{list<string>, list<string>}|null Functions and classes; null when the file cannot be read.
     */
    private function searchFile(string $file, OpenNamesData $open): ?array
    {
        $start = is_readable($file) ? file_get_contents($file, length: 5) : false;
        if ($start !== false && preg_match(self::START, $start) === 0 && ($open->classes === [] || filesize($file) > self::LONGEST)) {
            return [[], $open->classes === [] ? [] : $this->mentioned($file, $open)];
        }
        $source = $start === false || !$this->memory->holds((int) filesize($file)) ? false : file_get_contents($file);

        return $source === false ? null : $this->declarations($source, $open);
    }

    /**
     * Lists what a source may declare and extend.
     *
     * Its text only tells whether it must be parsed. It decides on its own about a source that is too long, cannot be parsed or
     * can be read in two ways, where every name counts.
     *
     * @param string $source Contents of a file.
     * @param OpenNamesData $open Names of the selected files.
     * @return array{list<string>, list<string>} Functions and classes.
     */
    private function declarations(string $source, OpenNamesData $open): array
    {
        $text = new DeclarationText($source);
        $declares = preg_match(self::START, $source) !== 0;
        $isCode = str_contains($source, '<?');
        $shared = $declares ? $text->functionNamespaces($open) : [];
        $parents = $isCode ? $text->extendedClasses($open) : [];
        if ($shared === [] && $parents === [] && !($isCode && $open->classes !== [] && $text->mentionsAlias())) {
            return [[], []];
        }

        $parsed = strlen($source) > self::LONGEST ? null : $this->parsed($source);
        if ($parsed === null || $parsed->isAmbiguous) {
            return [$declares ? $text->functions($open) : [], $parents];
        }
        $extended = ClassHierarchy::extendedIn($parsed->nodes);

        return [
            $shared === [] ? [] : array_map(strval(...), array_keys(FunctionNameResolver::declaredIn($parsed->nodes))),
            $extended === null ? $open->classNames() : array_values(array_intersect($open->classNames(), $extended)),
        ];
    }

    /**
     * Lists the classes that a file too long to be read at once may extend: those it mentions, if it has PHP code extending one, and all if it may give classes another name.
     *
     * @param string $file Readable file.
     * @param OpenNamesData $open Names of the selected files.
     * @return list<string> Lower-case fully qualified class names.
     */
    private function mentioned(string $file, OpenNamesData $open): array
    {
        $sought = array_fill_keys(['<?', 'extends', 'class_alias', ...array_map(strval(...), array_keys($open->classes))], false);
        $overlap = max(array_map(strlen(...), array_map(strval(...), array_keys($sought))));
        $size = filesize($file);
        for ($offset = 0; $offset < $size; $offset += self::LONGEST) {
            $part = file_get_contents($file, offset: $offset, length: self::LONGEST + $overlap);
            foreach ($sought as $name => $isFound) {
                $sought[$name] = $isFound || $part === false || stripos($part, (string) $name) !== false;
            }
        }

        return match (true) {
            !$sought['<?'] => [],
            $sought['class_alias'] => $open->classNames(),
            $sought['extends'] => array_merge(...array_values(array_intersect_key($open->classes, array_filter($sought)))),
            default => [],
        };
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
