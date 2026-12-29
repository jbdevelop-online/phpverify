<?php

declare(strict_types=1);

namespace PHPVerify\Runner;

use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PHPVerify\Contract\ClassHierarchy;
use PHPVerify\Contract\Data\ProjectEvidenceData;
use PHPVerify\Contract\FunctionNameResolver;
use PHPVerify\Project\Data\OpenNamesData;
use PHPVerify\Project\Data\SourceFileData;
use PHPVerify\Project\DeclarationText;
use PHPVerify\Runner\Data\ConfigurationData;
use PHPVerify\Runner\Data\ProblemData;

/**
 * Searches a project for the functions that files outside a selection declare in its namespaces and for the classes of
 * the selection that they extend, without running any code.
 *
 * The project is the nearest directory from the working directory upwards with a `composer.json`, or else the one of the
 * configuration file. All its files are searched whatever their extension, excluded ones and installed packages included,
 * and so is what its `composer.json` loads from elsewhere. Links are followed; `.git` directories are left out.
 */
final readonly class ProjectEvidenceFinder
{
    /** Bytes of the longest file that is parsed, and of the parts in which longer ones without a namespace are read. */
    private const int LONGEST = 1 << 20;

    /** First bytes of a file that can declare a namespace, which PHP allows only as the first statement. */
    private const string START = '~^(?:<\?(?!xml)|#!)~i';

    private Parser $parser;

    /**
     * @param Parser|null $parser Source parser; null uses the host PHP version.
     */
    public function __construct(?Parser $parser = null)
    {
        $this->parser = $parser ?? (new ParserFactory())->createForHostVersion();
    }

    /**
     * Searches the project around a selection.
     *
     * @param list<SourceFileData> $files Selected files.
     * @param ConfigurationData $configuration Configuration of the run.
     * @param string $workingDirectory Absolute directory that relative paths start from.
     * @return ProjectEvidenceData Functions that may be declared, classes that may be extended, and the first reason why others may be too.
     */
    public function find(array $files, ConfigurationData $configuration, string $workingDirectory): ProjectEvidenceData
    {
        $paths = new PathResolver($workingDirectory);
        [$open, $settled] = $this->read($files);
        if ($open->isEmpty()) {
            return new ProjectEvidenceData();
        }

        $directory = $this->projectDirectory($paths) ?? $configuration->directory;
        if ($directory === null) {
            return new ProjectEvidenceData(gap: 'neither composer.json nor ' . ConfigurationLoader::DEFAULT_FILE . ' marks the project directory', accepted: $configuration->acceptsAssumptions);
        }
        [$roots, $gaps] = $this->roots($directory, $paths);
        $selected = array_column(array_map(static fn (SourceFileData $file): array => [(string) realpath($paths->absolute($file->path)), $file->path], $files), 1, 0);
        $declared = $extended = $visited = [];
        foreach ($roots as $root) {
            foreach ($this->files($root, $paths, $visited) as $candidate) {
                $path = $candidate instanceof ProblemData ? null : $selected[(string) realpath($paths->absolute($candidate))] ?? null;
                if ($path !== null && isset($settled[$path])) {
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

        foreach (array_diff_key($selected, $visited) as $path) {
            $gaps[] = "{$path} is outside the project directory";
        }

        return new ProjectEvidenceData($declared, $gaps[0] ?? null, $configuration->acceptsAssumptions, $extended);
    }

    /**
     * Reads the selected files.
     *
     * @param list<SourceFileData> $files Selected files.
     * @return array{OpenNamesData, array<string, true>} Their names, and as keys the paths of the files that can be read in one way only, whose declarations the verification knows.
     */
    private function read(array $files): array
    {
        $settled = [];
        $parse = function () use ($files, &$settled): iterable {
            foreach ($files as $file) {
                $nodes = $this->parsed($file->source);
                if ($nodes !== null && !$this->isAmbiguous()) {
                    $settled[$file->path] = true;
                }
                yield $nodes ?? [];
            }
        };
        $open = OpenNamesData::of($parse());

        return [$open, $settled];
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
     * @param string $file File.
     * @param OpenNamesData $open Names of the selected files.
     * @return array{list<string>, list<string>}|null Lower-case fully qualified function and class names; null when the file cannot be read. Of a file that is too long, cannot be parsed or can be read in two ways, every name counts.
     */
    private function search(string $file, OpenNamesData $open): ?array
    {
        $start = is_readable($file) ? file_get_contents($file, length: 5) : false;
        $declares = $start !== false && preg_match(self::START, $start) !== 0;
        if ($start !== false && !$declares && ($open->classes === [] || filesize($file) > self::LONGEST)) {
            return [[], $open->classes === [] ? [] : $this->mentioned($file, $open->classes)];
        }
        $source = $start === false ? false : file_get_contents($file);
        if ($source === false) {
            return null;
        }
        $text = new DeclarationText($source);
        $shared = $declares ? $text->functionNamespaces($open) : [];
        $parents = str_contains($source, '<?') ? $text->extendedClasses($open) : [];
        if ($shared === [] && $parents === []) {
            return [[], []];
        }

        $nodes = strlen($source) > self::LONGEST ? null : $this->parsed($source);
        if ($nodes !== null && !$this->isAmbiguous()) {
            return [
                $shared === [] ? [] : array_map(strval(...), array_keys(FunctionNameResolver::declaredIn($nodes))),
                array_values(array_intersect($parents, ClassHierarchy::extendedIn($nodes) ?? $parents)),
            ];
        }

        return [$declares ? $text->functions($open) : [], $parents];
    }

    /**
     * Lists the classes that a file too long to be parsed may extend: those it mentions, if it has PHP code extending one.
     *
     * @param string $file Readable file.
     * @param array<string, list<string>> $classes Lower-case fully qualified class names by their last part.
     * @return list<string> Lower-case fully qualified class names.
     */
    private function mentioned(string $file, array $classes): array
    {
        $sought = array_fill_keys(['<?', 'extends', 'class_alias', ...array_map(strval(...), array_keys($classes))], false);
        $overlap = max(array_map(strlen(...), array_map(strval(...), array_keys($sought))));
        $size = filesize($file);
        for ($offset = 0; $offset < $size; $offset += self::LONGEST) {
            $part = file_get_contents($file, offset: $offset, length: self::LONGEST + $overlap);
            foreach ($sought as $name => $isFound) {
                $sought[$name] = $isFound || $part === false || stripos($part, (string) $name) !== false;
            }
        }

        return $sought['<?'] && ($sought['extends'] || $sought['class_alias']) ? array_merge(...array_values(array_intersect_key($classes, array_filter($sought)))) : [];
    }

    /**
     * Parses a source.
     *
     * @param string $source PHP source.
     * @return list<Node>|null Name-resolved nodes, or null when the source is not valid.
     */
    private function parsed(string $source): ?array
    {
        try {
            return array_values((new NodeTraverser(new NameResolver()))->traverse($this->parser->parse($source) ?? []));
        } catch (Error) {
            return null;
        }
    }

    /**
     * Tells whether the source parsed last has a short opening tag outside PHP code.
     *
     * Such a tag starts code or is text, depending on the setting `short_open_tag` of the application. The tokens show the
     * first one under either setting of the host.
     *
     * @return bool True when the source can be read in two ways.
     */
    private function isAmbiguous(): bool
    {
        foreach ($this->parser->getTokens() as $token) {
            if ($token->is(T_OPEN_TAG) && $token->text === '<?' || $token->is(T_INLINE_HTML) && str_contains($token->text, '<?')) {
                return true;
            }
        }

        return false;
    }
}
