<?php

declare(strict_types=1);

namespace PHPVerify\Contract;

use PhpParser\NameContext;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\NodeVisitorAbstract;
use PHPVerify\Analysis\Compiler\NameScope;
use PHPVerify\Contract\Data\LexicalScopeData;

/**
 * Replaces `self` by the name of the class whose declaration contains it, in parameter, return and property types, in
 * `new self(...)` and in `self::CONSTANT`, so that everything reading these sees an ordinary class name. Traverse with it after a name resolver.
 *
 * PHP binds `self` lexically: inside an anonymous class it is that class, in a trait the class using it, and in an
 * interface the interface. None of these has a name to write here, or one that is supported, so `self` remains and is
 * reported. Enums resolve it themselves, together with `static`. The late-bound `static` and `parent` are never replaced.
 *
 * Contracts are strings, so what names mean there is recorded for the attributes and loops they are written in.
 */
final class SelfTypeResolver extends NodeVisitorAbstract
{
    /** @var list<Stmt\ClassLike|null> */
    private array $declarations = [];

    /**
     * @param NameContext|null $names Namespace and imports the name resolver before this visitor maintains, to be recorded for contracts; null records none.
     * @param Name\FullyQualified|null $class Class that `self` denotes outside the declarations traversed, as in a contract expression; null for none.
     */
    public function __construct(private readonly ?NameContext $names = null, private readonly ?Name\FullyQualified $class = null) {}

    /**
     * Enters a declaration that decides what `self` denotes, or replaces `self` in a node.
     *
     * @inheritDoc
     */
    public function enterNode(Node $node): null
    {
        if ($this->delimits($node)) {
            $this->declarations[] = $node instanceof Stmt\ClassLike ? $node : null;
        } elseif ($node instanceof Node\Param || $node instanceof Stmt\Property) {
            $node->type = $this->resolved($node->type);
        } elseif ($node instanceof Node\FunctionLike && property_exists($node, 'returnType')) {
            $node->returnType = $this->resolved($node->returnType);
        } elseif ($node instanceof Expr\New_) {
            $node->class = $this->resolved($node->class);
        } elseif ($node instanceof Expr\ClassConstFetch) {
            $node->class = $this->resolved($node->class);
            $node->setAttribute(NameScope::ENCLOSING_CLASS, $this->replacement()?->toLowerString());
        }
        if ($this->names !== null && ($node instanceof Node\Attribute || $node instanceof Stmt\While_ || $node instanceof Stmt\Do_ || $node instanceof Stmt\For_ || $node instanceof Stmt\Foreach_)) {
            (new LexicalScopeData(clone $this->names, $this->enclosing()))->record($node);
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
            array_pop($this->declarations);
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
     * Returns the class, interface or enum whose code is traversed.
     *
     * @return Name\FullyQualified|null Name, or null outside of one, in a trait and in an anonymous class.
     */
    private function enclosing(): ?Name\FullyQualified
    {
        if ($this->declarations === []) {
            return $this->class;
        }
        $declaration = $this->declarations[array_key_last($this->declarations)];

        return $declaration?->name === null || $declaration->namespacedName === null || $declaration instanceof Stmt\Trait_ ? null : new Name\FullyQualified($declaration->namespacedName->toString());
    }

    /**
     * Returns the name to write for `self`.
     *
     * @return Name\FullyQualified|null Name, or null where `self` remains.
     */
    private function replacement(): ?Name\FullyQualified
    {
        return $this->declarations === [] || $this->declarations[array_key_last($this->declarations)] instanceof Stmt\Class_ ? $this->enclosing() : null;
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
        $class = $this->replacement();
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
