<?php

declare(strict_types=1);

namespace PHPVerify\Project;

use PhpParser\Error;
use PhpParser\Node;
use PHPVerify\Analysis\Heap\ClassAliasReader;
use PHPVerify\Project\Data\ClassHeaderData;
use PHPVerify\Project\Data\ClassMembersData;
use PHPVerify\Project\Enum\ShortTags;
use ReflectionClass;

/**
 * The classes and traits all files of a project declare.
 *
 * Every file is read once, when it is added, and only the names in its class heads are kept. The few files whose members or
 * aliases matter are parsed when they are asked for.
 */
final class DeclaredClasses
{
    /** What a file with the head of a class or trait contains. */
    private const string HEAD = '~\b(?:class|trait)[\s/#(]~i';

    /** What such a file contains if its classes can matter to others. */
    private const string RELATED = '~extends|trait\s~i';

    /** @var array<string, list<array{ClassHeaderData, string}>> Classes and their files by the name of their parent. */
    private array $children = [];

    /** @var array<string, list<string>> Files by the class or trait they declare. */
    private array $files = [];

    /** @var array<string, true> Files that declare traits, as keys. */
    private array $composing = [];

    /** @var list<string> Files that mention class_alias(). */
    private array $renaming = [];

    /** @var list<string> Files that may have related classes, but are too large to be read. */
    private array $unread = [];

    /** @var array<string, list<string>>|null Classes by the other names they visibly have; null until they are needed. */
    private ?array $aliases = null;

    /** @var array<string, list<ClassMembersData>> Classes and traits by file. */
    private array $members = [];

    /**
     * @param \Closure(string): (SourceText|null) $sources Returns the contents of an added file by its name.
     * @param SourceReader $reader Parses files.
     * @param ClassHeaderReader $headers Reads the heads of classes.
     * @param ClassOutlineReader $outlines Reads their members.
     * @param ClassAliasReader $aliasReader Finds other names of classes.
     */
    public function __construct(
        private readonly \Closure $sources,
        private readonly SourceReader $reader = new SourceReader(),
        private readonly ClassHeaderReader $headers = new ClassHeaderReader(),
        private readonly ClassOutlineReader $outlines = new ClassOutlineReader(),
        private readonly ClassAliasReader $aliasReader = new ClassAliasReader(),
    ) {}

    /**
     * Adds a file.
     *
     * @param string $file Name of the file.
     * @param SourceText $text Its contents.
     */
    public function add(string $file, SourceText $text): void
    {
        if ($text->find('~<\?~') === null) {
            return;
        }
        if ($text->find('~class_alias~i') !== null) {
            $this->renaming[] = $file;
        }
        if ($text->find(self::HEAD) === null) {
            return;
        }
        try {
            $headers = $this->headers->read($text);
        } catch (MemoryLimitException) {
            if ($text->find(self::RELATED) !== null) {
                $this->unread[] = $file;
            }

            return;
        }
        foreach ($headers as $header) {
            if ($header->name !== null) {
                $this->files[$header->name][] = $file;
            }
            if ($header->parent !== null) {
                $this->children[$header->parent][] = [$header, $file];
            }
            if ($header->isTrait) {
                $this->composing[$file] = true;
            }
        }
    }

    /**
     * Lists the classes that extend a class by one of its names.
     *
     * @param string $parent Lower-case fully qualified name.
     * @return list<array{ClassHeaderData, string}> Heads and files.
     */
    public function childrenOf(string $parent): array
    {
        return $this->children[$parent] ?? [];
    }

    /**
     * Lists the names that classes extend.
     *
     * @return list<string> Lower-case fully qualified names.
     */
    public function parents(): array
    {
        return array_map(strval(...), array_keys($this->children));
    }

    /**
     * Lists the files whose classes are not known.
     *
     * @return list<string> Names of files too large to be read.
     */
    public function unread(): array
    {
        return $this->unread;
    }

    /**
     * Tells whether PHP or a file of the project shows what a class name means.
     *
     * @param string $name Lower-case fully qualified name.
     * @param array<string, true> $given Names that led to this one, as keys.
     * @return bool False when it may be another name of any class.
     */
    public function isKnown(string $name, array $given = []): bool
    {
        if (isset($this->files[$name]) || (class_exists($name, false) && (new ReflectionClass($name))->isInternal())) {
            return true;
        }
        $classes = isset($given[$name]) ? [] : $this->aliases()[$name] ?? [];

        return $classes !== [] && array_filter($classes, fn (string $class): bool => !$this->isKnown($class, $given + [$name => true])) === [];
    }

    /**
     * Lists the names that a class visibly has besides its own.
     *
     * @param string $class Lower-case fully qualified class name.
     * @return list<string> Lower-case fully qualified names, those given to one of these names included.
     */
    public function otherNames(string $class): array
    {
        $names = [];
        for ($pending = [$class]; $pending !== [];) {
            $name = array_pop($pending);
            foreach ($this->aliases() as $alias => $classes) {
                if (in_array($name, $classes, true) && !in_array((string) $alias, [$class, ...$names], true)) {
                    $names[] = $pending[] = (string) $alias;
                }
            }
        }

        return $names;
    }

    /**
     * Reads the declarations with a head.
     *
     * @param ClassHeaderData $header Head of a class.
     * @param string $file File declaring it.
     * @return list<ClassMembersData> Declarations; none where the file cannot be parsed.
     */
    public function declarations(ClassHeaderData $header, string $file): array
    {
        return array_values(array_filter($this->membersIn($file), static fn (ClassMembersData $class): bool => $class->header == $header));
    }

    /**
     * Reads the traits a name may mean.
     *
     * @param string $name Lower-case fully qualified name.
     * @return list<ClassMembersData>|null Traits, or null when a file declaring it cannot be parsed. None where nothing declares it.
     */
    public function traits(string $name): ?array
    {
        $traits = [];
        foreach ($this->files[$name] ?? [] as $file) {
            $found = array_filter($this->membersIn($file), static fn (ClassMembersData $trait): bool => $trait->header->name === $name);
            if ($found === []) {
                return null;
            }
            array_push($traits, ...$found);
        }

        return $traits;
    }

    /**
     * Reads all traits.
     *
     * @return list<ClassMembersData>|null Traits, or null when a file declaring one cannot be parsed.
     */
    public function allTraits(): ?array
    {
        $traits = [];
        foreach (array_keys($this->composing) as $file) {
            $found = array_filter($this->membersIn((string) $file), static fn (ClassMembersData $trait): bool => $trait->header->isTrait);
            if ($found === []) {
                return null;
            }
            array_push($traits, ...$found);
        }

        return $traits;
    }

    /**
     * Lists the names that class_alias() visibly gives classes.
     *
     * @return array<string, list<string>> Classes by their other names.
     */
    private function aliases(): array
    {
        if ($this->aliases === null) {
            $this->aliases = [];
            foreach ($this->renaming as $file) {
                foreach ($this->aliasReader->in($this->parsed($file)) as $alias) {
                    if ($alias->class !== null && $alias->alias !== null) {
                        $this->aliases[$alias->alias][] = $alias->class;
                    }
                }
            }
        }

        return $this->aliases;
    }

    /**
     * Reads the classes and traits of a file.
     *
     * @param string $file Name of an added file.
     * @return list<ClassMembersData> Classes and traits; none where the file cannot be parsed.
     */
    private function membersIn(string $file): array
    {
        return $this->members[$file] ??= $this->outlines->read($this->parsed($file));
    }

    /**
     * Parses a file.
     *
     * @param string $file Name of an added file.
     * @return list<Node> Name-resolved nodes for every meaning of its short tags; none when it is not valid, too long or too large for the memory there is.
     */
    private function parsed(string $file): array
    {
        $source = ($this->sources)($file)?->whole();
        $nodes = [];
        foreach ($source === null ? [] : ShortTags::in($source) as $tags) {
            try {
                array_push($nodes, ...$this->reader->read($tags->normalize($source))->nodes);
            } catch (Error|MemoryLimitException) {
                continue;
            }
        }

        return $nodes;
    }
}
