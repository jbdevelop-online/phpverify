<?php

declare(strict_types=1);

namespace PHPVerify\Project;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PHPVerify\Analysis\Heap\PropertyWriteScanner;
use PHPVerify\Project\Data\ClassHeaderData;
use PHPVerify\Project\Data\ClassMembersData;

/**
 * Lists the members through which a class or trait may influence objects of a class it extends or is used by.
 */
final class ClassOutlineReader
{
    /** Methods that PHP runs where code reads, writes or releases an object. */
    private const array IMPLICIT = ['__get', '__set', '__isset', '__unset', '__destruct'];

    /**
     * @param PropertyWriteScanner $writes Finds code that changes properties without naming them.
     */
    public function __construct(private readonly PropertyWriteScanner $writes = new PropertyWriteScanner()) {}

    /**
     * Reads the classes and traits declared anywhere in a source.
     *
     * @param list<Node> $nodes Name-resolved nodes.
     * @return list<ClassMembersData> Classes and traits in source order.
     */
    public function read(array $nodes): array
    {
        return array_values(array_map(fn (Stmt\Class_|Stmt\Trait_ $class): ClassMembersData => new ClassMembersData(
            new ClassHeaderData($class->namespacedName?->toLowerString(), $class instanceof Stmt\Class_ ? $class->extends?->toLowerString() : null, $class instanceof Stmt\Trait_),
            $this->methods($class),
            $this->properties($class),
            array_intersect_key($this->methods($class), array_fill_keys(self::IMPLICIT, true)) !== [] || $this->writes->walksObjects($class->stmts),
            $this->traits($class),
            $this->overriding($class),
            $class instanceof Stmt\Class_ && $class->isAbstract() && $class->implements !== [],
        ), (new NodeFinder())->find($nodes, static fn (Node $node): bool => $node instanceof Stmt\Class_ || $node instanceof Stmt\Trait_)));
    }

    /**
     * Lists the methods a class declares, by the names it gives those of its traits too.
     *
     * @param Stmt\ClassLike $class Class or trait.
     * @return array<string, true> Lower-case names as keys, without those a trait has under its own names.
     */
    private function methods(Stmt\ClassLike $class): array
    {
        $names = array_map(static fn (Stmt\ClassMethod $method): string => $method->name->toLowerString(), $class->getMethods());
        foreach ($class->getTraitUses() as $use) {
            foreach ($use->adaptations as $adaptation) {
                if ($adaptation instanceof Stmt\TraitUseAdaptation\Alias && $adaptation->newName !== null) {
                    $names[] = $adaptation->newName->toLowerString();
                }
            }
        }

        return array_fill_keys($names, true);
    }

    /**
     * Lists the methods that PHP requires a class to inherit because it marks its own as overriding them.
     *
     * @param Stmt\ClassLike $class Class or trait.
     * @return array<string, true> Lower-case names as keys; none where an interface or trait of the class may declare them instead.
     */
    private function overriding(Stmt\ClassLike $class): array
    {
        if (!$class instanceof Stmt\Class_ || $class->implements !== [] || $class->getTraitUses() !== []) {
            return [];
        }
        $names = [];
        foreach ($class->getMethods() as $method) {
            foreach ($method->attrGroups as $group) {
                foreach ($group->attrs as $attribute) {
                    if ($attribute->name->toLowerString() === 'override') {
                        $names[$method->name->toLowerString()] = true;
                    }
                }
            }
        }
        /* PHP adds the interface Stringable. */
        unset($names['__tostring']);

        return $names;
    }

    /**
     * Lists the properties a class declares or its code names, of whatever object.
     *
     * @param Stmt\ClassLike $class Class or trait.
     * @return array<string, true>|null Names as keys; null when its code computes a name or may write properties without naming them.
     */
    private function properties(Stmt\ClassLike $class): ?array
    {
        if ($this->writes->writesUnnamed($class->stmts)) {
            return null;
        }
        $names = [];
        foreach ((new NodeFinder())->find($class->stmts, static fn (Node $node): bool => $node instanceof Node\PropertyItem || $node instanceof Expr\PropertyFetch || $node instanceof Expr\NullsafePropertyFetch || ($node instanceof Node\Param && $node->isPromoted())) as $node) {
            $name = $node instanceof Node\Param ? ($node->var instanceof Expr\Variable ? $node->var->name : null) : $node->name ?? null;
            if (!is_string($name) && !$name instanceof Node\Identifier) {
                return null;
            }
            $names[(string) $name] = true;
        }

        return $names;
    }

    /**
     * Lists the traits a class uses itself.
     *
     * @param Stmt\ClassLike $class Class or trait with resolved names.
     * @return list<string> Lower-case fully qualified names.
     */
    private function traits(Stmt\ClassLike $class): array
    {
        return array_merge(...array_map(static fn (Stmt\TraitUse $use): array => array_map(static fn (Node\Name $name): string => $name->toLowerString(), $use->traits), $class->getTraitUses()));
    }
}
