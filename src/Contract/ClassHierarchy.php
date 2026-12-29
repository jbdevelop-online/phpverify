<?php

declare(strict_types=1);

namespace PHPVerify\Contract;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PHPVerify\Contract\Data\ProjectEvidenceData;

/**
 * Which classes of the analysed source extend which, and whether subclasses the analysis does not see may exist.
 */
final class ClassHierarchy
{
    /** @var array<string, list<string>> */
    private array $children = [];

    /** @var array<string, string> */
    private array $unseen = [];

    private bool $aliasesAny = false;

    /** @var array<string, Stmt\Trait_|null> */
    private array $traits = [];

    /** @var array<string, array<string, true>> */
    private array $families = [];

    /**
     * @param list<Node> $nodes Name-resolved top-level nodes of the source.
     * @param array<string, Stmt\Class_|null> $declarations Classes by lower-case fully qualified name; null for those declared more than once.
     * @param ProjectEvidenceData $outside What is known about other code.
     */
    public function __construct(array $nodes, private readonly array $declarations, private readonly ProjectEvidenceData $outside)
    {
        $known = [];
        foreach ($declarations as $key => $declaration) {
            if ($declaration !== null) {
                $known[spl_object_id($declaration)] = $key;
            }
        }
        foreach ((new NodeFinder())->find($nodes, static fn (Node $node): bool => $node instanceof Stmt\Class_ || $node instanceof Stmt\Trait_ || self::isAlias($node)) as $node) {
            if ($node instanceof Stmt\Trait_) {
                $trait = $node->namespacedName?->toLowerString() ?? '';
                $this->traits[$trait] = array_key_exists($trait, $this->traits) ? null : $node;
            } elseif ($node instanceof Expr\FuncCall) {
                $this->recordAlias($node);
            } elseif ($node instanceof Stmt\Class_ && $node->extends !== null) {
                $parent = $node->extends->toLowerString();
                $child = $known[spl_object_id($node)] ?? null;
                if ($child === null) {
                    $this->unseen[$parent] ??= "a class declared in line {$node->getStartLine()} under no certain name extends it";
                } else {
                    $this->children[$parent][] = $child;
                }
            }
        }
    }

    /**
     * Lists the classes that code extends, or gives another name under which it may be extended.
     *
     * @param list<Node> $nodes Name-resolved nodes.
     * @return list<string>|null Lower-case fully qualified names; null when an alias of a computed class may be of any.
     */
    public static function extendedIn(array $nodes): ?array
    {
        $names = [];
        foreach ((new NodeFinder())->find($nodes, static fn (Node $node): bool => $node instanceof Stmt\Class_ || self::isAlias($node)) as $node) {
            $name = $node instanceof Expr\FuncCall ? self::aliased($node) : ($node instanceof Stmt\Class_ ? $node->extends?->toLowerString() ?? '' : '');
            if ($name === null) {
                return null;
            }
            $names[$name] = $name;
        }

        return array_values($names);
    }

    /**
     * Returns the declaration of a class.
     *
     * @param string $class Lower-case fully qualified class name.
     * @return Stmt\Class_|null Declaration, or null when the source does not declare it exactly once.
     */
    public function declaration(string $class): ?Stmt\Class_
    {
        return $this->declarations[$class] ?? null;
    }

    /**
     * Lists the ancestors of a class, as far as the source declares each of them once.
     *
     * @param string $class Lower-case fully qualified class name.
     * @return list<string> Lower-case names, the parent first.
     */
    public function ancestors(string $class): array
    {
        $ancestors = [];
        for ($parent = $this->parentOf($class); $parent !== null && ($this->declarations[$parent] ?? null) !== null && $parent !== $class && !in_array($parent, $ancestors, true); $parent = $this->parentOf($parent)) {
            $ancestors[] = $parent;
        }

        return $ancestors;
    }

    /**
     * Returns the first ancestor of a class that the source does not declare exactly once.
     *
     * @param string $class Lower-case fully qualified class name.
     * @return string|null Name, or null when every ancestor is known.
     */
    public function unknownAncestor(string $class): ?string
    {
        $ancestors = $this->ancestors($class);

        return $this->declarations[$ancestors === [] ? $class : $ancestors[array_key_last($ancestors)]]?->extends?->toString();
    }

    /**
     * Lists the classes of the source that extend a class, directly or not.
     *
     * @param string $class Lower-case fully qualified class name.
     * @return list<string> Lower-case names.
     */
    public function descendants(string $class): array
    {
        $descendants = [];
        $pending = $this->children[$class] ?? [];
        while ($pending !== []) {
            $child = array_shift($pending);
            if (!isset($descendants[$child])) {
                $descendants[$child] = $child;
                $pending = [...$pending, ...$this->children[$child] ?? []];
            }
        }

        return array_values($descendants);
    }

    /**
     * Explains why a class may have subclasses that are not among its descendants.
     *
     * @param string $class Lower-case fully qualified class name.
     * @return string|null Reason as a clause, or null when it is final or all its subclasses are known.
     */
    public function unseenSubclass(string $class): ?string
    {
        foreach ([$class, ...$this->descendants($class)] as $extended) {
            if (($this->declarations[$extended] ?? null)?->isFinal() === true) {
                continue;
            }
            $reason = $this->unseen[$extended] ?? ($this->aliasesAny ? 'class_alias() may give it another name to extend' : $this->outside->extending($extended));
            if ($reason !== null) {
                return $extended === $class ? $reason : 'its subclass ' . $this->declarations[$extended]?->namespacedName?->toString() . ' is not final either, and ' . $reason;
            }
        }

        return null;
    }

    /**
     * Returns the classes related to a class by inheritance, among whose code protected members are accessible.
     *
     * @param string|null $class Lower-case fully qualified class name; null for code outside classes.
     * @return array<string, true> Its ancestors, its descendants and itself, by lower-case name.
     */
    public function family(?string $class): array
    {
        return $class === null ? [] : $this->families[$class] ??= array_fill_keys([$class, ...$this->ancestors($class), ...$this->descendants($class)], true);
    }

    /**
     * Returns the class a declared class extends.
     *
     * @param string $class Lower-case fully qualified class name.
     * @return string|null Lower-case name, or null without one.
     */
    private function parentOf(string $class): ?string
    {
        return ($this->declarations[$class] ?? null)?->extends?->toLowerString();
    }

    /**
     * Lists the traits whose members a class has, those used by its traits included.
     *
     * @param string $class Lower-case fully qualified class name.
     * @return list<Stmt\Trait_>|null Traits, or null when the source does not declare each of them exactly once.
     */
    public function traits(string $class): ?array
    {
        $names = static fn (Stmt\ClassLike $user): array => array_merge(...array_map(static fn (Stmt\TraitUse $use): array => array_map(static fn (Node\Name $name): string => $name->toLowerString(), $use->traits), $user->getTraitUses()));
        $declaration = $this->declaration($class);
        $pending = $declaration === null ? [] : $names($declaration);
        $traits = [];
        while ($pending !== []) {
            $name = array_pop($pending);
            $trait = $this->traits[$name] ?? null;
            if ($trait === null) {
                return null;
            }
            if (!isset($traits[$name])) {
                $traits[$name] = $trait;
                $pending = [...$pending, ...$names($trait)];
            }
        }

        return array_values($traits);
    }

    /**
     * Records that a class gets another name, under which it may be extended.
     *
     * @param Expr\FuncCall $call Function call.
     */
    private function recordAlias(Expr\FuncCall $call): void
    {
        $name = self::aliased($call);
        if ($name === null) {
            $this->aliasesAny = true;
        } else {
            $this->unseen[$name] ??= 'class_alias() gives it another name to extend';
        }
    }

    /**
     * Tells whether code may give a class another name.
     *
     * @param list<Node> $nodes Name-resolved nodes.
     * @return bool True when it mentions class_alias().
     */
    public static function renamesIn(array $nodes): bool
    {
        return (new NodeFinder())->findFirst($nodes, static fn (Node $node): bool => self::isAlias($node) || ($node instanceof Node\Scalar\String_ && strtolower(ltrim($node->value, '\\')) === 'class_alias')) !== null;
    }

    /**
     * Tells whether a node is a call giving a class another name.
     *
     * @param Node $node Any node.
     * @return bool True for a call of class_alias().
     */
    private static function isAlias(Node $node): bool
    {
        return $node instanceof Expr\FuncCall && $node->name instanceof Node\Name && strtolower($node->name->getLast()) === 'class_alias';
    }

    /**
     * Returns the class that gets another name.
     *
     * @param Expr\FuncCall $call Call of class_alias().
     * @return string|null Lower-case fully qualified name, or null when it is computed.
     */
    private static function aliased(Expr\FuncCall $call): ?string
    {
        $class = $call->isFirstClassCallable() ? null : ($call->getArgs()[0] ?? null);

        return match (true) {
            $class?->name !== null || $class?->unpack === true => null,
            $class?->value instanceof Node\Scalar\String_ => strtolower(ltrim($class->value->value, '\\')),
            $class?->value instanceof Expr\ClassConstFetch && $class->value->class instanceof Node\Name && !$class->value->class->isSpecialClassName() => $class->value->class->toLowerString(),
            default => null,
        };
    }
}
