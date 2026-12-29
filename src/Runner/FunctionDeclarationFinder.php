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
    /** Bytes of the longest file that is parsed. */
    private const int LONGEST = 1 << 20;

    /** First bytes of a file that can declare a namespace, which PHP allows only as the first statement. */
    private const string START = '~^(?:<\?(?!xml)|#!)~i';

    /** ASCII characters that end a name, which may contain any other byte. */
    private const string DELIMITERS = "\0\t\n\v\f\r !\"#$%&'()*+,-./:;<=>?@[]^`{|}~";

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
     * @return FunctionEvidenceData Functions that may be declared, and the first reason why others may be too.
     */
    public function find(array $files, ConfigurationData $configuration, string $workingDirectory): FunctionEvidenceData
    {
        $paths = new PathResolver($workingDirectory);
        $namespaces = [];
        foreach ($files as $file) {
            $namespaces += array_fill_keys($this->namesAfter('namespace', $file->source), true);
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
                $names = $candidate instanceof ProblemData ? null : $this->declaredIn($paths->absolute($candidate), array_map(strval(...), array_keys($namespaces)));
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
     * Only files containing the name of such a namespace where a declaration can have it are parsed. Every function named
     * in a file counts if the file is too long to parse, is not valid PHP or can be read in two ways.
     *
     * @param string $file Absolute path.
     * @param non-empty-list<string> $namespaces Lower-case names of the namespaces.
     * @return list<string>|null Lower-case fully qualified names, or null when the file cannot be read.
     */
    private function declaredIn(string $file, array $namespaces): ?array
    {
        $start = is_readable($file) ? file_get_contents($file, length: 5) : false;
        $source = $start !== false && preg_match(self::START, $start) !== 0 ? file_get_contents($file) : $start;
        if ($source === false) {
            return null;
        }
        if ($source === $start || stripos($source, 'function') === false) {
            return [];
        }
        $shared = array_values(array_filter($namespaces, static fn (string $namespace): bool => preg_match('~(?<=[\s/])' . preg_quote($namespace, '~') . '(?=[\s;{/#?])~i', $source) !== 0));
        if ($shared === []) {
            return [];
        }
        $functions = strlen($source) > self::LONGEST ? null : $this->parsed($source);

        return $functions ?? array_merge(...array_map(fn (string $namespace): array => array_map(static fn (string $function): string => "{$namespace}\\{$function}", $this->namesAfter('function', $source)), $shared));
    }

    /**
     * Lists the functions a source declares according to its syntax.
     *
     * A short opening tag outside PHP code starts code or is text, depending on the setting `short_open_tag` of the
     * application. The tokens show the first such tag under either setting of the host.
     *
     * @param string $source PHP source.
     * @return list<string>|null Lower-case fully qualified names, or null when the source is not valid or has such a tag.
     */
    private function parsed(string $source): ?array
    {
        try {
            $nodes = (new NodeTraverser(new NameResolver()))->traverse($this->parser->parse($source) ?? []);
        } catch (Error) {
            return null;
        }
        foreach ($this->parser->getTokens() as $token) {
            if ($token->is(T_OPEN_TAG) && $token->text === '<?' || $token->is(T_INLINE_HTML) && str_contains($token->text, '<?')) {
                return null;
            }
        }

        return array_map(strval(...), array_keys(FunctionNameResolver::declaredIn(array_values($nodes))));
    }

    /**
     * Lists the names that follow a word anywhere in a source, also in comments, strings and text.
     *
     * If the word is a keyword, PHP allows only white space, comments and `&` before the name. All of them are skipped from
     * the keyword on, so the name is found however the rest of the source is read.
     *
     * @param string $word Lower-case keyword.
     * @param string $source PHP source.
     * @return list<string> Distinct lower-case names.
     */
    private function namesAfter(string $word, string $source): array
    {
        $source = strtolower($source);
        $names = [];
        for ($at = strpos($source, $word); $at !== false; $at = strpos($source, $word, $at)) {
            $at += strlen($word);
            do {
                $start = $at;
                $at += strspn($source, " \t\r\n&", $at);
                if (substr_compare($source, '/*', $at, 2) === 0) {
                    $end = strpos($source, '*/', $at + 2);
                    $at = $end === false ? strlen($source) : $end + 2;
                } elseif (substr_compare($source, '//', $at, 2) === 0 || substr_compare($source, '#', $at, 1) === 0) {
                    $at += strcspn($source, "\r\n", $at);
                }
            } while ($at > $start);
            $length = strcspn($source, self::DELIMITERS, $at);
            $names[substr($source, $at, $length)] = true;
        }

        return array_map(strval(...), array_keys(array_diff_key($names, ['' => true])));
    }
}
