<?php

declare(strict_types=1);

namespace PHPVerify\Project;

use PhpParser\Error;
use PHPVerify\Analysis\Heap\ClassAliasReader;
use PHPVerify\Contract\Data\ClassOutlineData;
use PHPVerify\Project\Data\ClassHeaderData;
use PHPVerify\Project\Data\ClassMembersData;
use PHPVerify\Project\Data\OpenNamesData;
use ReflectionClass;

/**
 * Finds which classes of a project may extend others, and what they declare.
 *
 * A class can only be extended by code that names a parent. That name means the class declared under it, or one to which a
 * call of class_alias() visibly gives it. If the project shows neither, it may be another name of any class, whichever way
 * PHP is made to call class_alias(), so that no code needs to be recognised as such a call. Likewise a trait that nothing
 * declares may be another name of any trait of the project.
 */
final class SubclassIndex
{
    /** A short opening tag, which starts code or is text depending on the setting `short_open_tag`. */
    private const string SHORT_TAG = '~<\?(?!php\b|=|xml\b)~i';

    /** Bytes of the longest file whose members are read. */
    private const int LONGEST = 1 << 20;

    /** @var array<string, list<array{ClassHeaderData, string}>> Classes and their files by the name of their parent. */
    private array $children = [];

    /** @var array<string, bool> Whether the project declares a class, by name. */
    private array $declared = [];

    /** @var array<string, list<string>> Files that may declare a class or trait, by its name without namespace. */
    private array $mentioning = [];

    /** @var list<string> Files that may declare traits. */
    private array $composing = [];

    /** @var array{array<string, true>|null, array<string, true>|null}|null Methods and properties of all traits; null until they are needed. */
    private ?array $anyTrait = null;

    /** @var list<string> Files that mention class_alias(). */
    private array $renaming = [];

    /** @var array<string, list<array{ClassHeaderData, string}>> Those that only short tags make code, in files that are then not valid PHP. */
    private array $doubtful = [];

    /** @var list<string> Files with classes that extend others, but too large to tell which. */
    private array $unread = [];

    /** @var array<string, list<ClassMembersData>> Classes and traits by file. */
    private array $members = [];

    /**
     * @param \Closure(string): string $sources Returns the contents of an added file by its name.
     * @param SourceReader $reader Parses files.
     * @param ClassHeaderReader $headers Reads the heads of classes.
     * @param ClassOutlineReader $outlines Reads their members.
     * @param ClassAliasReader $aliases Finds other names of classes.
     * @param MemoryBudget $memory Tells which files are too large.
     */
    public function __construct(
        private readonly \Closure $sources,
        private readonly SourceReader $reader = new SourceReader(),
        private readonly ClassHeaderReader $headers = new ClassHeaderReader(),
        private readonly ClassOutlineReader $outlines = new ClassOutlineReader(),
        private readonly ClassAliasReader $aliases = new ClassAliasReader(),
        private readonly MemoryBudget $memory = new MemoryBudget(),
    ) {}

    /**
     * Adds a file.
     *
     * @param string $file Name of the file.
     * @param string $source Its contents.
     */
    public function add(string $file, string $source): void
    {
        if (!str_contains($source, '<?')) {
            return;
        }
        if (stripos($source, 'class_alias') !== false) {
            $this->renaming[] = $file;
        }
        preg_match_all('~\b(?:class|trait)\s+([\w\x80-\xff]+)~i', $source, $matches);
        foreach (array_unique(array_map(strtolower(...), $matches[1])) as $name) {
            $this->mentioning[$name][] = $file;
        }
        if (preg_match('~\btrait\s+[\w\x80-\xff]~i', $source) === 1) {
            $this->composing[] = $file;
        }
        if (stripos($source, 'extends') === false) {
            return;
        }
        try {
            [$headers, $doubtful] = $this->headersOf($source);
        } catch (MemoryLimitException) {
            $this->addUnread($file);

            return;
        }
        foreach ($headers as $header) {
            if ($header->name !== null) {
                $this->declared[$header->name] = true;
            }
            if ($header->parent !== null) {
                $this->children[$header->parent][] = [$header, $file];
            }
        }
        foreach ($doubtful as $header) {
            if ($header->parent !== null) {
                $this->doubtful[$header->parent][] = [$header, $file];
            }
        }
    }

    /**
     * Adds a file that extends classes, but is too large for the memory there is.
     *
     * @param string $file Name of the file.
     */
    public function addUnread(string $file): void
    {
        $this->unread[] = $file;
    }

    /**
     * Lists the classes that may extend those of a source.
     *
     * @param OpenNamesData $open Classes of the source that may be extended.
     * @param array<string, true> $analysed Names of the added files whose classes the analysis knows, as keys.
     * @return array<string, list<ClassOutlineData>> Classes by the one they may extend, directly or not; under an empty name those that may extend any.
     */
    public function subclasses(OpenNamesData $open, array $analysed): array
    {
        if ($open->classes === []) {
            return [];
        }
        $aliases = $this->aliasedClasses();
        $subclasses = [];
        foreach ($open->classNames() as $class) {
            $unknown = array_filter([...$this->children[$class] ?? [], ...$this->doubtful[$class] ?? []], static fn (array $child): bool => !isset($analysed[$child[1]]));
            $renamed = array_map(fn (string $name): array => $this->children[$name] ?? [], $this->otherNames($class, $aliases));
            $subclasses[$class] = $this->below(array_merge($unknown, ...$renamed), $aliases, static fn (string $file): string => $file . (isset($analysed[$file]) ? ' may extend it through a class or name that is not analysed' : ', which is not analysed, may extend it'));
        }
        $unread = array_map(static fn (string $file): ClassOutlineData => new ClassOutlineData(null, "{$file}, which is too large to be read, may extend it"), $this->unread);
        $subclasses[''] = array_merge($unread, ...array_map(
            fn (int|string $parent): array => $this->isKnown((string) $parent, $aliases)
                ? []
                : $this->below($this->children[$parent], $aliases, static fn (string $file): string => "{$file} may extend it as {$parent}, which nothing in the project declares"),
            array_keys($this->children),
        ));

        return array_filter($subclasses);
    }

    /**
     * Reads the heads of the classes in a source, whether short tags start code or not.
     *
     * @param string $source Contents of a file.
     * @return array{list<ClassHeaderData>, list<ClassHeaderData>} Heads, and those apart that only short tags make code where that would not be valid PHP.
     * @throws MemoryLimitException When the tokens do not fit.
     */
    private function headersOf(string $source): array
    {
        $this->memory->admit($source);
        $headers = $this->headers->read($source);
        if (preg_match(self::SHORT_TAG, $source) === 0) {
            return [$headers, []];
        }
        $code = (string) preg_replace(self::SHORT_TAG, '<?php ', $source);
        $others = array_values(array_udiff($this->headers->read($code), $headers, static fn (ClassHeaderData $a, ClassHeaderData $b): int => [$a->name, $a->parent] <=> [$b->name, $b->parent]));

        return $others !== [] && $this->parsed($code) === null ? [$headers, $others] : [[...$headers, ...$others], []];
    }

    /**
     * Reads the heads of the classes in an added file again.
     *
     * @param string $file Name of the file.
     * @return list<ClassHeaderData>|null Heads, without those that only short tags make code in a file that is then not valid PHP; null when the tokens do not fit in memory.
     */
    private function headersIn(string $file): ?array
    {
        try {
            return $this->headersOf(($this->sources)($file))[0];
        } catch (MemoryLimitException) {
            return null;
        }
    }

    /**
     * Lists the names that class_alias() visibly gives classes.
     *
     * @return array<string, list<string>> Classes by their other names.
     */
    private function aliasedClasses(): array
    {
        $aliases = [];
        foreach ($this->renaming as $file) {
            foreach ($this->aliases->in($this->parsed(($this->sources)($file)) ?? []) as $alias) {
                if ($alias->class !== null && $alias->alias !== null) {
                    $aliases[$alias->alias][] = $alias->class;
                }
            }
        }

        return $aliases;
    }

    /**
     * Lists the names that a class visibly has besides its own.
     *
     * @param string $class Lower-case fully qualified class name.
     * @param array<string, list<string>> $aliases Classes by their other names.
     * @return list<string> Lower-case fully qualified names, those given to one of these names included.
     */
    private function otherNames(string $class, array $aliases): array
    {
        $names = [];
        for ($pending = [$class]; $pending !== [];) {
            $name = array_pop($pending);
            foreach ($aliases as $alias => $classes) {
                if (in_array($name, $classes, true) && !in_array((string) $alias, [$class, ...$names], true)) {
                    $names[] = $pending[] = (string) $alias;
                }
            }
        }

        return $names;
    }

    /**
     * Tells whether the project or PHP shows what a class name means.
     *
     * @param string $name Lower-case fully qualified name.
     * @param array<string, list<string>> $aliases Classes by their other names.
     * @param array<string, true> $given Names that led to this one, as keys.
     * @return bool False when it may be another name of any class.
     */
    private function isKnown(string $name, array $aliases, array $given = []): bool
    {
        $classes = isset($given[$name]) ? [] : $aliases[$name] ?? [];

        return $this->isDeclared($name) || ($classes !== [] && array_filter($classes, fn (string $class): bool => !$this->isKnown($class, $aliases, $given + [$name => true])) === []);
    }

    /**
     * Tells whether PHP or a file of the project declares a class.
     *
     * @param string $name Lower-case fully qualified class name.
     * @return bool True for a class of the project or of PHP.
     */
    private function isDeclared(string $name): bool
    {
        if (!isset($this->declared[$name])) {
            $this->declared[$name] = class_exists($name, false) && (new ReflectionClass($name))->isInternal();
            foreach ($this->declared[$name] ? [] : $this->mentioning[substr((string) strrchr("\\{$name}", '\\'), 1)] ?? [] as $file) {
                if (array_filter($this->headersIn($file) ?? [], static fn (ClassHeaderData $header): bool => $header->name === $name) !== []) {
                    $this->declared[$name] = true;
                    break;
                }
            }
        }

        return $this->declared[$name];
    }

    /**
     * Describes classes and all that extend them.
     *
     * @param list<array{ClassHeaderData, string}> $classes Classes and their files.
     * @param array<string, list<string>> $aliases Classes by their other names.
     * @param \Closure(string): string $reason Explains by the file of a class why it may be a subclass.
     * @return list<ClassOutlineData> Classes, each once.
     */
    private function below(array $classes, array $aliases, \Closure $reason): array
    {
        $outlines = $seen = [];
        while ($classes !== []) {
            [$header, $file] = array_shift($classes);
            $key = serialize([$header, $file]);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            array_push($outlines, ...$this->outline($header, $file, $reason($file)));
            foreach ($header->name === null ? [] : [$header->name, ...$this->otherNames($header->name, $aliases)] as $name) {
                array_push($classes, ...$this->children[$name] ?? []);
            }
        }

        return $outlines;
    }

    /**
     * Describes what the declarations of a class show.
     *
     * @param ClassHeaderData $header Head of the class.
     * @param string $file File declaring it.
     * @param string $reason Why it may be a subclass.
     * @return non-empty-list<ClassOutlineData> One for each declaration with this head; one that tells nothing where the file cannot be parsed.
     */
    private function outline(ClassHeaderData $header, string $file, string $reason): array
    {
        $outlines = [];
        foreach ($this->membersIn($file) as $class) {
            if ($class->header == $header) {
                [$methods, $properties] = $this->withTraits($class);
                $outlines[] = new ClassOutlineData($header->name, $reason, $methods, $properties);
            }
        }

        return $outlines === [] ? [new ClassOutlineData($header->name, $reason)] : $outlines;
    }

    /**
     * Adds the members a class has from traits.
     *
     * @param ClassMembersData $class Class or trait.
     * @param array<string, true> $using Traits that led to this one, as keys.
     * @return array{array<string, true>|null, array<string, true>|null} Methods and properties; null when they may be any.
     */
    private function withTraits(ClassMembersData $class, array $using = []): array
    {
        [$methods, $properties] = [$class->methods, $class->properties];
        foreach (array_diff($class->traits, array_map(strval(...), array_keys($using))) as $name) {
            $traits = array_filter(array_merge(...array_map($this->membersIn(...), $this->mentioning[substr((string) strrchr("\\{$name}", '\\'), 1)] ?? [])), static fn (ClassMembersData $trait): bool => $trait->header->name === $name);
            foreach ($traits === [] ? [null] : $traits as $trait) {
                [$more, $others] = $trait === null ? $this->ofAnyTrait() : $this->withTraits($trait, $using + [$name => true]);
                $methods = $methods === null || $more === null ? null : $methods + $more;
                $properties = $properties === null || $others === null ? null : $properties + $others;
            }
        }

        return [$methods, $properties];
    }

    /**
     * Lists what a trait that nothing declares may have, since it can only be another name of one that is declared.
     *
     * @return array{array<string, true>|null, array<string, true>|null} Methods and properties of all traits; null when one cannot be read or may touch any property.
     */
    private function ofAnyTrait(): array
    {
        if ($this->anyTrait === null) {
            $methods = $properties = [];
            foreach ($this->composing as $file) {
                $members = $this->membersIn($file);
                if ($members === [] && $this->headersIn($file) !== []) {
                    $methods = $properties = null;
                    break;
                }
                foreach ($members as $trait) {
                    $methods += $trait->methods;
                    $properties = $properties === null || $trait->properties === null ? null : $properties + $trait->properties;
                }
            }
            $this->anyTrait = [$methods, $properties];
        }

        return $this->anyTrait;
    }

    /**
     * Reads the classes and traits of a file.
     *
     * @param string $file Name of an added file.
     * @return list<ClassMembersData> Classes and traits; none where the file cannot be parsed.
     */
    private function membersIn(string $file): array
    {
        return $this->members[$file] ??= $this->outlines->read($this->parsed(($this->sources)($file)) ?? []);
    }

    /**
     * Parses a source.
     *
     * @param string $source PHP source.
     * @return list<\PhpParser\Node>|null Name-resolved nodes, or null when it is not valid, too long or too large for the memory there is.
     */
    private function parsed(string $source): ?array
    {
        try {
            return strlen($source) > self::LONGEST ? null : $this->reader->read($source)->nodes;
        } catch (Error|MemoryLimitException) {
            return null;
        }
    }
}
