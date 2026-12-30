<?php

declare(strict_types=1);

namespace PHPVerify\Contract;

use PhpParser\Node;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PHPVerify\Contract\Data\ClassOutlineData;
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

    /** @var array<string, Stmt\Trait_|null> */
    private array $traits = [];

    /** @var array<string, array<string, true>> */
    private array $families = [];

    /** @var array<string, array<string, true>> */
    private array $inheritable = [];

    /** @var array<string, list<ClassOutlineData>> */
    private array $possible = [];

    /** @var array<string, true> */
    private array $hindering = [];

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
        foreach ((new NodeFinder())->find($nodes, static fn (Node $node): bool => $node instanceof Stmt\Class_ || $node instanceof Stmt\Trait_) as $node) {
            if ($node instanceof Stmt\Trait_) {
                $trait = $node->namespacedName?->toLowerString() ?? '';
                $this->traits[$trait] = array_key_exists($trait, $this->traits) ? null : $node;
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
     * Explains why objects of a class may be of a subclass that is not among its descendants, whatever that declares.
     *
     * @param string $class Lower-case fully qualified class name.
     * @return string|null Reason as a clause, or null when it is final or all its subclasses are known.
     */
    public function unseenSubclass(string $class): ?string
    {
        return $this->unseen($class, static fn (): bool => true);
    }

    /**
     * Explains why a subclass that is not among the descendants of a class may have its own version of a method.
     *
     * @param string $class Lower-case fully qualified class name.
     * @param string $method Method name in any case.
     * @return string|null Reason as a clause, or null when no such subclass declares it.
     */
    public function unseenOverride(string $class, string $method): ?string
    {
        return $this->unseen($class, static fn (ClassOutlineData $subclass): bool => $subclass->methods === null || isset($subclass->methods[strtolower($method)]));
    }

    /**
     * Explains why a subclass that is not among the descendants of a class may change what its properties hold or do.
     *
     * @param string $class Lower-case fully qualified class name.
     * @return string|null Reason as a clause, or null when no such subclass touches a property it can access or has code that runs when one is accessed.
     */
    public function unseenAccess(string $class): ?string
    {
        return $this->unseen($class, $this->accesses(...));
    }

    /**
     * Tells whether unseenAccess() has no reason, without counting one among those given.
     *
     * @param string $class Lower-case fully qualified class name.
     * @return bool True when only code of the source changes what the properties hold or do.
     */
    public function isAccessKnown(string $class): bool
    {
        $given = $this->hindering;
        $reason = $this->unseenAccess($class);
        $this->hindering = $given;

        return $reason === null;
    }

    /**
     * Tells whether a possible subclass may change what the properties of the class it extends hold or do.
     *
     * @param ClassOutlineData $subclass Possible subclass.
     * @param string $extended Lower-case fully qualified name of the class it extends.
     * @return bool True when it touches a property it can access, or may do so without such access.
     */
    private function accesses(ClassOutlineData $subclass, string $extended): bool
    {
        $inheritable = $this->inheritable($extended);

        return $subclass->reachesPrivate || array_intersect_key($subclass->properties ?? $inheritable, $inheritable) !== [];
    }

    /**
     * Explains why a class may have a subclass of some kind that is not among its descendants.
     *
     * @param string $class Lower-case fully qualified class name.
     * @param \Closure(ClassOutlineData, string): bool $matters Selects the possible subclasses that count, given the class they extend.
     * @return string|null Reason as a clause.
     */
    private function unseen(string $class, \Closure $matters): ?string
    {
        foreach ([$class, ...$this->descendants($class)] as $extended) {
            if (($this->declarations[$extended] ?? null)?->isFinal() === true) {
                continue;
            }
            $related = $this->family($extended);
            $reason = $this->unseen[$extended] ?? $this->outside->unlisted($extended);
            $files = [];
            foreach ($reason === null ? $this->possibleSubclasses($extended) : [] as $subclass) {
                if (!isset($related[$subclass->name ?? '']) && $matters($subclass, $extended)) {
                    $first ??= $subclass->reason;
                    $files[$subclass->file] = true;
                }
            }
            if ($files !== []) {
                $this->hindering += $files;
                $reason = $first . (count($files) > 1 ? ', and ' . (count($files) - 1) . ' more ' . (count($files) > 2 ? 'files' : 'file') . ' may too' : '');
            }
            if ($reason !== null) {
                return $extended === $class ? $reason : 'its subclass ' . $this->declarations[$extended]?->namespacedName?->toString() . ' is not final either, and ' . $reason;
            }
        }

        return null;
    }

    /**
     * Lists the classes outside the source that PHP may load as subclasses of a class.
     *
     * One that must inherit a method can only extend the class if that, or another possible subclass between them, has it.
     *
     * @param string $class Lower-case fully qualified class name.
     * @return list<ClassOutlineData> Classes.
     */
    private function possibleSubclasses(string $class): array
    {
        if (isset($this->possible[$class])) {
            return $this->possible[$class];
        }
        $possible = [];
        $remaining = $this->outside->subclassesOf($class);
        $methods = $this->inheritableMethods($class);
        do {
            $found = $methods === null ? $remaining : array_filter($remaining, static fn (ClassOutlineData $subclass): bool => array_diff_key($subclass->overriding, $methods) === []);
            foreach ($found as $key => $subclass) {
                $methods = $methods === null || $subclass->methods === null || $subclass->hasUnlisted ? null : $methods + $subclass->methods;
                unset($remaining[$key]);
            }
            array_push($possible, ...$found);
        } while ($found !== []);

        return $this->possible[$class] = $possible;
    }

    /**
     * Lists the methods that a subclass of a class may override.
     *
     * @param string $class Lower-case fully qualified class name.
     * @return array<string, true>|null Lower-case names as keys, private ones included; null when traits or interfaces may add others.
     */
    private function inheritableMethods(string $class): ?array
    {
        $declaration = $this->declaration($class);
        if ($declaration === null || $this->unknownAncestor($class) !== null) {
            return null;
        }
        $names = [];
        foreach ([$declaration, ...array_map($this->declaration(...), $this->ancestors($class))] as $declaring) {
            if ($declaring === null || $declaring->getTraitUses() !== [] || ($declaration->isAbstract() && $declaring->implements !== [])) {
                return null;
            }
            foreach ($declaring->getMethods() as $method) {
                $names[$method->name->toLowerString()] = true;
            }
        }

        return $names;
    }

    /**
     * Lists the files whose classes some reason given so far concerns.
     *
     * @return list<string> Files in the order they were found.
     */
    public function hindering(): array
    {
        return array_map(strval(...), array_keys($this->hindering));
    }

    /**
     * Lists the properties of a class that its subclasses can access.
     *
     * @param string $class Lower-case fully qualified class name.
     * @return array<string, true> Names as keys, those of its ancestors included.
     */
    private function inheritable(string $class): array
    {
        if (!isset($this->inheritable[$class])) {
            $names = [];
            foreach ([$class, ...$this->ancestors($class)] as $declaring) {
                $declaration = $this->declaration($declaring);
                foreach ($declaration?->getProperties() ?? [] as $group) {
                    $names = [...$names, ...$group->isPrivate() ? [] : array_map(static fn (Node\PropertyItem $item): string => $item->name->toString(), $group->props)];
                }
                foreach ($declaration?->getMethod('__construct')?->params ?? [] as $parameter) {
                    if ($parameter->isPromoted() && !$parameter->isPrivate() && $parameter->var instanceof Node\Expr\Variable && is_string($parameter->var->name)) {
                        $names[] = $parameter->var->name;
                    }
                }
            }
            $this->inheritable[$class] = array_fill_keys($names, true);
        }

        return $this->inheritable[$class];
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
}
