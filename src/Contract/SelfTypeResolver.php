<?php

declare(strict_types=1);

namespace PHPVerify\Contract;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\NodeVisitorAbstract;
use PHPVerify\Analysis\Compiler\NameScope;

/**
 * Replaces `self` by the name of the class whose declaration contains it, in parameter, return and property types, in
 * `new self(...)` and in `self::CONSTANT`, so that everything reading these sees an ordinary class name. Traverse with it after a name resolver.
 *
 * PHP binds `self` lexically: inside an anonymous class it is that class, in a trait the class using it, and in an
 * interface the interface. None of these has a name to write here, or one that is supported, so `self` remains and is
 * reported. Enums resolve it themselves, together with `static`. The late-bound `static` and `parent` are never replaced.
 */
final class SelfTypeResolver extends NodeVisitorAbstract
{
    /** @var list<Name\FullyQualified|null> */
    private array $classes = [];

    /**
     * Enters a declaration that decides what `self` denotes, or replaces `self` in a node.
     *
     * @inheritDoc
     */
    public function enterNode(Node $node): null
    {
        if ($this->delimits($node)) {
            $this->classes[] = $node instanceof Stmt\Class_ && $node->name !== null && $node->namespacedName !== null ? new Name\FullyQualified($node->namespacedName->toString()) : null;
        } elseif ($node instanceof Node\Param || $node instanceof Stmt\Property) {
            $node->type = $this->resolved($node->type);
        } elseif ($node instanceof Node\FunctionLike && property_exists($node, 'returnType')) {
            $node->returnType = $this->resolved($node->returnType);
        } elseif ($node instanceof Expr\New_) {
            $node->class = $this->resolved($node->class);
        } elseif ($node instanceof Expr\ClassConstFetch) {
            $node->class = $this->resolved($node->class);
            $node->setAttribute(NameScope::ENCLOSING_CLASS, ($this->classes[array_key_last($this->classes) ?? 0] ?? null)?->toLowerString());
        }

        return null;
    }

    /**
     * Leaves a declaration that decides what `self` denotes.
     *
     * @inheritDoc
     */
    public function leaveNode(Node $node): null
    {
        if ($this->delimits($node)) {
            array_pop($this->classes);
        }

        return null;
    }

    /**
     * Tells whether `self` denotes something else inside a node: a class, or nothing inside a named function.
     *
     * @param Node $node Syntax node.
     * @return bool True for classes, interfaces, traits, enums and named functions.
     */
    private function delimits(Node $node): bool
    {
        return $node instanceof Stmt\ClassLike || $node instanceof Stmt\Function_;
    }

    /**
     * Replaces `self` in a type or in the class of a `new` expression.
     *
     * @template T of Node|null
     * @param T $type Type, class name, or anything else, which is returned unchanged.
     * @return T|Name\FullyQualified Node naming the class.
     */
    private function resolved(?Node $type): ?Node
    {
        $class = $this->classes === [] ? null : $this->classes[array_key_last($this->classes)];
        if ($class === null) {
            return $type;
        }
        if ($type instanceof Node\NullableType) {
            $type->type = $this->resolved($type->type);
        } elseif ($type instanceof Node\UnionType || $type instanceof Node\IntersectionType) {
            $type->types = array_map($this->resolved(...), $type->types);
        }

        return $type instanceof Name && $type->toLowerString() === 'self' ? new Name\FullyQualified($class->toString(), $type->getAttributes()) : $type;
    }
}
