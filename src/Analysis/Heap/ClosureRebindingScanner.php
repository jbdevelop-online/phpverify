<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Heap;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;

/**
 * Finds code that may run a closure as if it belonged to the class of another object, which gives it access to the
 * private properties of that object.
 */
final class ClosureRebindingScanner
{
    private const array METHODS = ['bind', 'bindto', 'call'];

    /**
     * @param PropertyWriteScanner $writes Finds closures that may write properties.
     */
    public function __construct(private readonly PropertyWriteScanner $writes = new PropertyWriteScanner()) {}

    /**
     * Finds every node that may rebind a closure.
     *
     * It matters only where some closure of the source {@see writes()} a property, however it is bound.
     *
     * @param list<Node> $nodes Name-resolved nodes of a file of the analysed source.
     * @return list<Node> Nodes in source order.
     */
    public function findRebindings(array $nodes): array
    {
        return array_values((new NodeFinder())->find($nodes, $this->rebinds(...)));
    }

    /**
     * Tells whether a node is a closure that writes a property.
     *
     * @param Node $node Any node.
     * @return bool True for a closure returning a reference too.
     */
    public function writes(Node $node): bool
    {
        return ($node instanceof Expr\Closure || $node instanceof Expr\ArrowFunction) && ($node->byRef || $this->writes->writesIn($node->getStmts()));
    }

    /**
     * Tells whether one node may rebind a closure or names a method that does.
     *
     * @param Node $node Any node.
     * @return bool False for `call()` of `$this` or without an object, as other classes have methods of that name.
     */
    private function rebinds(Node $node): bool
    {
        return match (true) {
            $node instanceof Expr\StaticCall => $this->mayBeClosure($node->class) && (!$node->name instanceof Node\Identifier || $node->name->toLowerString() === 'bind'),
            $node instanceof Expr\MethodCall, $node instanceof Expr\NullsafeMethodCall => $node->name instanceof Node\Identifier && match ($node->name->toLowerString()) {
                'bindto' => true,
                'call' => $this->mayBeClosure($node->var) && ($node->isFirstClassCallable() || $this->mayBeObject($node->getArgs()[0] ?? null)),
                default => false,
            },
            $node instanceof Node\Scalar\String_ => preg_match('/^\\\\?closure::(bind|call)$|^bindto$/i', $node->value) === 1,
            $node instanceof Expr\Array_ => count($node->items) === 2 && $node->items[1]?->value instanceof Node\Scalar\String_
                && in_array(strtolower($node->items[1]->value->value), self::METHODS, true) && $this->mayBeClosure($node->items[0]->value),
            default => false,
        };
    }

    /**
     * Tells whether a class or receiver may be Closure or a closure.
     *
     * @param Node $target Class name or expression.
     * @return bool False for another class named in the source, `$this` and literals.
     */
    private function mayBeClosure(Node $target): bool
    {
        return match (true) {
            $target instanceof Node\Name => $target->toLowerString() === 'closure',
            $target instanceof Expr\ClassConstFetch && $target->class instanceof Node\Name && $target->name instanceof Node\Identifier && $target->name->toLowerString() === 'class' => $this->mayBeClosure($target->class),
            $target instanceof Expr\Variable => $target->name !== 'this',
            $target instanceof Node\Scalar\String_ => strtolower(ltrim($target->value, '\\')) === 'closure',
            default => !$target instanceof Node\Scalar,
        };
    }

    /**
     * Tells whether the first argument of `call()` may be the object to bind to.
     *
     * @param Node\Arg|null $argument First argument, if any.
     * @return bool False for literals, arrays and class names, which Closure::call() rejects.
     */
    private function mayBeObject(?Node\Arg $argument): bool
    {
        return $argument !== null && ($argument->unpack || !($argument->value instanceof Node\Scalar || $argument->value instanceof Expr\Array_
            || ($argument->value instanceof Expr\ClassConstFetch && $argument->value->name instanceof Node\Identifier && $argument->value->name->toLowerString() === 'class')));
    }
}
