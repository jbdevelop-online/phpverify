<?php

declare(strict_types=1);

namespace PHPVerify\Runner;

use PhpParser\Error;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PHPVerify\Contract\Data\FunctionEvidenceData;
use PHPVerify\Contract\FunctionNameResolver;
use PHPVerify\Project\Data\SourceFileData;
use PHPVerify\Runner\Data\ConfigurationData;
use PHPVerify\Runner\Data\ProblemData;

/**
 * Searches a project for the functions that files outside a selection declare in its namespaces, without running any code.
 *
 * The project is the nearest directory from the working directory upwards with a `composer.json`, or else the one of the
 * configuration file. All its files are searched whatever their extension, excluded ones and installed packages included,
 * and so is what its `composer.json` loads from elsewhere. Links are followed; `.git` directories are left out.
 */
final readonly class FunctionDeclarationFinder
{
    /** Bytes read at once; a longer file is not parsed, so every function named in it counts as declared. */
    private const int CHUNK = 1 << 20;

    /** Bytes of a chunk searched again with the next one, longer than a declaration up to its name. */
    private const int OVERLAP = 4096;

    /** White space and comments between a keyword and a name. */
    private const string GAP = '(?:\s|/\*.*?\*/|(?:\#|//)[^\r\n]*[\r\n])';

    private const string NAMESPACES = '~\bnamespace' . self::GAP . '++([\w\\\\\x80-\xff]+)~is';

    private const string FUNCTIONS = '~\bfunction(?:' . self::GAP . '|&)++([\w\x80-\xff]+)~is';

    private const string OPENING_TAGS = '~(<\?)~';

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
     * @param list<SourceFileData> $files Selected files, which are not searched themselves.
     * @param ConfigurationData $configuration Configuration of the run.
     * @param string $workingDirectory Absolute directory that relative paths start from.
     * @return FunctionEvidenceData Functions that may be declared, and the first reason why others may be too.
     */
    public function find(array $files, ConfigurationData $configuration, string $workingDirectory): FunctionEvidenceData
    {
        $paths = new PathResolver($workingDirectory);
        $namespaces = [];
        foreach ($files as $file) {
            $found = $this->matchesIn($file->source, self::NAMESPACES);
            if ($found === null) {
                return new FunctionEvidenceData(gap: "the namespaces of {$file->path} cannot be determined", accepted: $configuration->acceptsAssumptions);
            }
            $namespaces += $found;
        }
        if ($namespaces === []) {
            return new FunctionEvidenceData();
        }

        $directory = $this->projectDirectory($paths) ?? $configuration->directory;
        if ($directory === null) {
            return new FunctionEvidenceData(gap: 'neither composer.json nor ' . ConfigurationLoader::DEFAULT_FILE . ' marks the project directory', accepted: $configuration->acceptsAssumptions);
        }
        [$roots, $gaps] = $this->roots($directory, $paths);
        $selected = array_column(array_map(static fn (SourceFileData $file): array => [(string) realpath($paths->absolute($file->path)), $file->path], $files), 1, 0);
        $declared = $visited = [];
        foreach ($roots as $root) {
            foreach ($this->search($root, $paths, $visited) as $candidate) {
                if (is_string($candidate) && isset($selected[(string) realpath($paths->absolute($candidate))])) {
                    continue;
                }
                $names = $candidate instanceof ProblemData ? null : $this->declaredIn($paths->absolute($candidate), $namespaces);
                if ($names === null) {
                    $gaps[] = ($candidate instanceof ProblemData ? $candidate->path : $candidate) . ' cannot be read';
                } else {
                    $declared += array_fill_keys($names, $candidate);
                }
            }
        }

        foreach (array_diff_key($selected, $visited) as $path) {
            $gaps[] = "{$path} is outside the project directory";
        }

        return new FunctionEvidenceData($declared, $gaps[0] ?? null, $configuration->acceptsAssumptions);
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
    private function search(string $path, PathResolver $paths, array &$visited): iterable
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
                yield from $this->search($paths->join($path, $entry), $paths, $visited);
            }
        }
    }

    /**
     * Lists the functions a file may declare in given namespaces.
     *
     * @param string $file Absolute path.
     * @param array<string, true> $namespaces Lower-case names of the namespaces.
     * @return list<string>|null Lower-case fully qualified names, or null when the file cannot be read.
     */
    private function declaredIn(string $file, array $namespaces): ?array
    {
        $found = $this->matches($file, self::NAMESPACES);
        $shared = $found === null ? [] : array_keys(array_intersect_key($found, $namespaces));
        $functions = $shared === [] ? [] : $this->matches($file, self::FUNCTIONS);
        $tags = $functions === [] ? [] : $this->matches($file, self::OPENING_TAGS);
        if ($found === null || $functions === null || $tags === null) {
            return null;
        }
        if ($functions === [] || $tags === []) {
            return [];
        }

        return $this->parsed($file) ?? array_merge(...array_map(static fn (string $namespace): array => array_map(static fn (int|string $function): string => "{$namespace}\\{$function}", array_keys($functions)), $shared));
    }

    /**
     * Lists the functions a file declares according to its syntax.
     *
     * @param string $file Absolute path of a readable file.
     * @return list<string>|null Lower-case fully qualified names, or null when the file is too long or not valid PHP.
     */
    private function parsed(string $file): ?array
    {
        if (filesize($file) > self::CHUNK) {
            return null;
        }
        try {
            $nodes = (new NodeTraverser(new NameResolver()))->traverse($this->parser->parse((string) file_get_contents($file)) ?? []);
        } catch (Error) {
            return null;
        }

        return array_map(strval(...), array_keys(FunctionNameResolver::declaredIn(array_values($nodes))));
    }

    /**
     * Collects what the first group of a pattern matches anywhere in a file.
     *
     * @param string $file Absolute path.
     * @param string $pattern Regular expression matching at most as many bytes as chunks overlap.
     * @return array<string, true>|null Lower-case matches as keys, or null when the file cannot be searched.
     */
    private function matches(string $file, string $pattern): ?array
    {
        $stream = is_readable($file) ? fopen($file, 'rb') : false;
        if ($stream === false) {
            return null;
        }
        $found = [];
        $rest = '';
        try {
            while (!feof($stream)) {
                $chunk = fread($stream, self::CHUNK);
                $matches = $chunk === false ? null : $this->matchesIn($rest . $chunk, $pattern);
                if ($matches === null) {
                    return null;
                }
                $found += $matches;
                $rest = substr($rest . $chunk, -self::OVERLAP);
            }
        } finally {
            fclose($stream);
        }

        return $found;
    }

    /**
     * Collects what the first group of a pattern matches in a text.
     *
     * @param string $text Text.
     * @param string $pattern Regular expression.
     * @return array<string, true>|null Lower-case matches as keys, or null when matching fails.
     */
    private function matchesIn(string $text, string $pattern): ?array
    {
        return preg_match_all($pattern, $text, $matches) === false ? null : array_fill_keys(array_map(strtolower(...), $matches[1]), true);
    }
}
