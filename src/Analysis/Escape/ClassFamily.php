<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Escape;

use PhpParser\Node;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;

/**
 * The names under which code may declare that it holds an object of a class or of a subclass.
 */
final readonly class ClassFamily
{
    /** Types that admit objects without naming their class. */
    private const array OPEN = ['mixed', 'object', 'iterable', 'callable'];

    /** @var array<string, true> Names of the class and its known subclasses. */
    private array $created;

    /** @var array<string, true> These, and the classes and interfaces they extend and implement. */
    private array $types;

    /** @var array<string, true> Classes and traits in whose code `$this` may be such an object. */
    private array $code;

    /** @var bool Whether the objects have methods the source does not declare. */
    public bool $hasForeignCode;

    /**
     * @param SourceCode $source Analysed source.
     * @param string $class Lower-case fully qualified class name.
     */
    public function __construct(SourceCode $source, public string $class)
    {
        $classes = $source->classes();
        $this->created = self::closure([$class], static fn (string $name): array => array_keys(array_filter($classes, static fn (array $declarations): bool => array_filter($declarations, static fn (Stmt\ClassLike $declaration): bool => $declaration instanceof Stmt\Class_ && $declaration->extends?->toLowerString() === $name) !== [])));
        $this->types = self::closure(array_map(strval(...), array_keys($this->created)), static fn (string $name): array => self::names(array_merge(...array_map(static fn (Stmt\ClassLike $declaration): array => match (true) {
            $declaration instanceof Stmt\Class_ => [...$declaration->extends === null ? [] : [$declaration->extends], ...$declaration->implements],
            $declaration instanceof Stmt\Interface_ => $declaration->extends,
            default => [],
        }, $classes[$name] ?? []))));
        $this->code = self::closure(array_map(strval(...), array_keys($this->types)), static fn (string $name): array => self::names(array_merge(...array_map(
            static fn (Stmt\ClassLike $declaration): array => array_merge(...array_map(static fn (Stmt\TraitUse $use): array => $use->traits, $declaration->getTraitUses())),
            $classes[$name] ?? [],
        ))));
        $extended = array_merge(...array_map(static fn (string|int $name): array => array_map(
            static fn (Stmt\ClassLike $declaration): ?string => $declaration instanceof Stmt\Class_ ? $declaration->extends?->toLowerString() : null,
            $classes[$name] ?? [],
        ), array_keys($this->types)));
        $traits = array_diff_key($this->code, $this->types);
        $this->hasForeignCode = array_diff_key(array_fill_keys(array_filter($extended), true) + $traits, $classes) !== [];
    }

    /**
     * Tells whether `$this` may be an object of the class in the code of a class-like.
     *
     * @param string $class Lower-case name of the class-like.
     * @return bool True for the class, its parents, its subclasses and their traits.
     */
    public function runs(string $class): bool
    {
        return isset($this->code[$class]);
    }

    /**
     * Tells whether a class name written in code stands for the class or a subclass.
     *
     * @param Name $name Resolved name.
     * @param string $context Lower-case name of the class-like containing it.
     * @return bool True when `new` with this name may create such an object.
     */
    public function creates(Name $name, string $context): bool
    {
        return match ($name->toLowerString()) {
            'self', 'static', 'parent' => $this->runs($context),
            default => isset($this->created[$name->toLowerString()]),
        };
    }

    /**
     * Tells whether a type names the class, a parent, a subclass or an interface of these.
     *
     * @param Node|null $type Declared type.
     * @param string $context Lower-case name of the class-like containing it.
     * @return bool True when it does; an absent type names nothing.
     */
    public function isNamedBy(?Node $type, string $context): bool
    {
        foreach (self::parts($type) as $part) {
            if ($part instanceof Name && (isset($this->types[$part->toLowerString()]) || ($part->isSpecialClassName() && $this->runs($context)))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Tells whether a value of a declared type is known to be possibly such an object wherever it is read.
     *
     * @param Node|null $type Declared type.
     * @param string $context Lower-case name of the class-like containing it.
     * @return bool False without a type, or if it admits objects of classes it does not name.
     */
    public function isKeptBy(?Node $type, string $context): bool
    {
        $open = array_filter(self::parts($type), static fn (Node $part): bool => $part instanceof Node\Identifier && in_array($part->toLowerString(), self::OPEN, true));

        return $open === [] && $this->isNamedBy($type, $context);
    }

    /**
     * Tells whether code uses a name of the class.
     *
     * @param array<string, true> $names Lower-case names as keys.
     * @return bool True when it does.
     */
    public function isMentioned(array $names): bool
    {
        return array_intersect_key($names, $this->types) !== [];
    }

    /**
     * Tells whether a string may name the class or a subclass, on its own or as the part of a name that is put together.
     *
     * @param string $text Lower-case text.
     * @return bool True for the name, also with a method or quoted as in serialized data, for the end of a qualified name and for a namespace it is in.
     */
    public function isNamedIn(string $text): bool
    {
        if ($text === '' || $text === '\\') {
            return false;
        }
        foreach (array_keys($this->created) as $class) {
            $class = (string) $class;
            $short = substr((string) strrchr("\\{$class}", '\\'), 1);
            $prefix = ltrim($text, '\\');
            if (str_ends_with($text, '\\') && $prefix !== '' && str_starts_with($class, $prefix)) {
                return true;
            }
            $before = $class === $short ? '(?:^\\\\?|["\'])' : '\\\\';
            if (str_contains($text, $short) && (
                preg_match("~{$before}" . preg_quote($short, '~') . '(?:$|::|["\'])~', $text) === 1
                || ($class !== $short && preg_match('~(?<![\w\x80-\xff])' . preg_quote($class, '~') . '(?![\w\x80-\xff])~', $text) === 1)
            )) {
                return true;
            }
        }

        return false;
    }

    /**
     * Lists the single types a declared type is made of.
     *
     * @param Node|null $type Declared type.
     * @return list<Node> Names and identifiers.
     */
    private static function parts(?Node $type): array
    {
        return match (true) {
            $type === null => [],
            $type instanceof Node\NullableType => [$type->type],
            $type instanceof Node\UnionType, $type instanceof Node\IntersectionType => array_merge(...array_map(self::parts(...), $type->types)),
            default => [$type],
        };
    }

    /**
     * Follows a relation between class-likes.
     *
     * @param list<string> $names Names to start from.
     * @param \Closure(string): list<int|string> $next Related names.
     * @return array<string, true> All names reached, as keys.
     */
    private static function closure(array $names, \Closure $next): array
    {
        $reached = [];
        while ($names !== []) {
            $name = (string) array_pop($names);
            if (!isset($reached[$name])) {
                $reached[$name] = true;
                array_push($names, ...array_map(strval(...), $next($name)));
            }
        }

        return $reached;
    }

    /**
     * Returns the text of names.
     *
     * @param array<Name> $names Resolved names.
     * @return list<string> Lower-case names.
     */
    private static function names(array $names): array
    {
        return array_values(array_map(static fn (Name $name): string => $name->toLowerString(), $names));
    }
}
