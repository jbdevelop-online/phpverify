<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Heap;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Finds code that may write, unset or take or hand out a reference to an object property, so that a class's writers can
 * be identified before trusting its objects.
 *
 * The scan is syntactic and conservative: any property passed to a call may be passed by reference, closures may
 * be bound to the class, and code run by eval, include or require may write anything the method could.
 */
class PropertyWriteScanner
{
    /**
     * Tells whether a function body may change object properties.
     *
     * @param Stmt\ClassMethod|Stmt\Function_ $function Function or method declaration.
     * @return bool True when some node may write a property.
     */
    public function writes(Stmt\ClassMethod|Stmt\Function_ $function): bool
    {
        return $this->writesIn([$function]);
    }

    /**
     * Tells whether any of the given nodes may write a property.
     *
     * @param list<Node> $nodes Statements or expressions to inspect, including their descendants.
     * @return bool True when some node may write a property.
     */
    public function writesIn(array $nodes): bool
    {
        return (new NodeFinder())->findFirst($nodes, $this->isWrite(...)) !== null;
    }

    /**
     * Tells whether a constructor may change properties of objects other than the one it creates, whose own properties
     * it may assign.
     *
     * @param Stmt\ClassMethod $constructor Constructor declaration.
     * @return bool True when some node may write a property other than by assigning a property of `$this`.
     */
    public function writesOthers(Stmt\ClassMethod $constructor): bool
    {
        return (new NodeFinder())->findFirst([$constructor], fn (Node $node): bool => $this->isWrite($node) && !$this->assignsOwn($node)) !== null;
    }

    /**
     * Tells whether a method may run the constructor of an existing object again.
     *
     * @param Stmt\ClassMethod $method Method declaration.
     * @return bool True for a call or callable naming the constructor and for calls whose target is computed.
     */
    public function reconstructs(Stmt\ClassMethod $method): bool
    {
        return (new NodeFinder())->findFirst($method->stmts ?? [], static fn (Node $node): bool => match (true) {
            $node instanceof Node\Expr\MethodCall, $node instanceof Node\Expr\NullsafeMethodCall => !$node->name instanceof Node\Identifier || $node->name->toLowerString() === '__construct',
            $node instanceof Node\Expr\FuncCall => !$node->name instanceof Node\Name,
            $node instanceof Node\Scalar\String_ => strtolower($node->value) === '__construct',
            default => false,
        }) !== null;
    }

    /**
     * Tells whether code may pass the properties of an object to a callback by reference or convert them in place, which
     * reaches private properties from any code, inside or outside the object's class.
     *
     * @param list<Node> $nodes Statements or expressions to inspect, including their descendants.
     * @return bool True when some node may call array_walk(), array_walk_recursive() or mb_convert_variables() on an object.
     */
    public function walksObjects(array $nodes): bool
    {
        return (new NodeFinder())->findFirst($nodes, $this->walks(...)) !== null;
    }

    /**
     * Finds every node for which walksObjects() holds.
     *
     * @param list<Node> $nodes Statements or expressions to inspect, including their descendants.
     * @return list<Node> Nodes that may change any object, in source order.
     */
    public function findWalks(array $nodes): array
    {
        return array_values((new NodeFinder())->find($nodes, $this->walks(...)));
    }

    /**
     * Tells whether a node assigns a value to a property of `$this` or to an element of one.
     *
     * @param Node $node Writing node.
     * @return bool True for assignments, compound assignments and increments, but not for references.
     */
    private function assignsOwn(Node $node): bool
    {
        $assigns = $node instanceof Expr\Assign || $node instanceof Expr\AssignOp || $node instanceof Expr\PreInc || $node instanceof Expr\PostInc || $node instanceof Expr\PreDec || $node instanceof Expr\PostDec;
        $target = $assigns ? $node->var : null;
        while ($target instanceof Expr\ArrayDimFetch) {
            $target = $target->var;
        }

        return $target instanceof Expr\PropertyFetch && $target->var instanceof Expr\Variable && $target->var->name === 'this';
    }

    /**
     * Tells whether one node may change a property.
     *
     * Override to recognise further writing constructs.
     *
     * @param Node $node Node of the body.
     * @return bool True for property writes, unsets, references, functions returning one, by-reference iteration, destructuring and array elements, properties passed to calls, code that may walk or convert an object, closures, eval, include and require.
     */
    protected function isWrite(Node $node): bool
    {
        return match (true) {
            $node instanceof Expr\Assign, $node instanceof Expr\AssignOp, $node instanceof Expr\AssignRef => $this->targetsProperty($node->var) || (($node instanceof Expr\AssignRef || $this->bindsReference($node->var)) && $this->targetsProperty($node->expr)),
            $node instanceof Expr\PreInc, $node instanceof Expr\PostInc, $node instanceof Expr\PreDec, $node instanceof Expr\PostDec => $this->targetsProperty($node->var),
            $node instanceof Stmt\Unset_ => array_filter($node->vars, $this->targetsProperty(...)) !== [],
            $node instanceof Stmt\Foreach_ => $this->targetsProperty($node->valueVar) || ($node->keyVar !== null && $this->targetsProperty($node->keyVar)) || $node->byRef || $this->bindsReference($node->valueVar),
            $this->walks($node) => true,
            $node instanceof Expr\CallLike => !$node->isFirstClassCallable() && array_filter($node->getArgs(), fn (Node\Arg $argument): bool => $this->targetsProperty($argument->value)) !== [],
            $node instanceof Node\ArrayItem => $node->byRef && $this->targetsProperty($node->value),
            $node instanceof Expr\Closure, $node instanceof Expr\ArrowFunction, $node instanceof Expr\Eval_, $node instanceof Expr\Include_ => true,
            $node instanceof Node\FunctionLike => $node->returnsByRef() && $this->exposesProperty($node),
            default => false,
        };
    }

    /**
     * Tells whether a function returning by reference may hand out a reference to a property.
     *
     * @param Node\FunctionLike $function Function declared with `&`.
     * @return bool True when it returns or yields a property or a part of one.
     */
    private function exposesProperty(Node\FunctionLike $function): bool
    {
        return (new NodeFinder())->findFirst($function->getStmts() ?? [], fn (Node $node): bool => ($node instanceof Stmt\Return_ && $this->targetsProperty($node->expr))
            || ($node instanceof Expr\Yield_ && $this->targetsProperty($node->value))) !== null;
    }

    /**
     * Tells whether a destructuring target takes a reference to an element of the destructured value.
     *
     * @param Node $target Assignment or iteration target.
     * @return bool True for a list containing a by-reference item at any depth.
     */
    private function bindsReference(Node $target): bool
    {
        return ($target instanceof Expr\List_ || $target instanceof Expr\Array_)
            && array_filter($target->items, fn (?Node\ArrayItem $item): bool => $item !== null && ($item->byRef || $this->bindsReference($item->value))) !== [];
    }

    /**
     * Tells whether a node may change the properties of an object from any code: it calls array_walk(),
     * array_walk_recursive() or mb_convert_variables() or names it in a string, or calls a function whose name is computed with such arguments.
     *
     * @param Node $node Any node.
     * @return bool True when the walked value may be an object.
     */
    private function walks(Node $node): bool
    {
        if ($node instanceof Node\Scalar\String_) {
            return $this->namesWalk($node->value);
        }

        $function = $node instanceof Expr\FuncCall && $node->name instanceof Node\Name ? $node->name->getLast() : '';
        if (!$node instanceof Expr\FuncCall || $node->isFirstClassCallable() || $this->namesWalk($function)) {
            return $this->namesWalk($function);
        }

        $arguments = array_values($node->getArgs());
        $uncertain = array_filter($arguments, static fn (Node\Arg $argument): bool => $argument->unpack || $argument->name !== null) !== [];

        return match (strtolower($function)) {
            '' => $this->mayDenoteWalk($node->name) && ($uncertain || $this->passesObject($arguments)),
            'call_user_func', 'forward_static_call' => $uncertain || ($this->mayDenoteWalk($arguments[0]->value ?? null) && $this->passesObject(array_slice($arguments, 1))),
            'call_user_func_array', 'forward_static_call_array' => $uncertain || $this->mayDenoteWalk($arguments[0]->value ?? null),
            default => false,
        };
    }

    /**
     * Tells whether a name is that of a function changing the properties of objects it is given.
     *
     * @param string $name Function name in any case, with or without a leading backslash.
     * @return bool True for array_walk(), array_walk_recursive() and mb_convert_variables().
     */
    private function namesWalk(string $name): bool
    {
        return in_array(strtolower(ltrim($name, '\\')), ['array_walk', 'array_walk_recursive', 'mb_convert_variables'], true);
    }

    /**
     * Tells whether a callable may denote a function walking objects. A literal string naming one is found on its own.
     *
     * @param Node|null $callable Called expression, or null when none is passed.
     * @return bool False for literal strings, closures and methods.
     */
    private function mayDenoteWalk(?Node $callable): bool
    {
        return $callable !== null && CallableEnum::of($callable) === CallableEnum::Computed;
    }

    /**
     * Tells whether positional arguments suffice to change an object: a first value that may be or hold one, or two
     * encodings and such a value.
     *
     * @param list<Node\Arg> $arguments Arguments of the call.
     * @return bool False without arguments and where the first and those after the second are literals.
     */
    private function passesObject(array $arguments): bool
    {
        unset($arguments[1]);

        return array_filter($arguments, static fn (Node\Arg $argument): bool => !LiteralValue::matches($argument->value)) !== [];
    }

    /**
     * Tells whether an expression denotes a property or a part of one, such as an element or a destructuring target.
     *
     * @param Node|null $node Target expression.
     * @return bool True when writing the expression writes a property.
     */
    private function targetsProperty(?Node $node): bool
    {
        return match (true) {
            $node instanceof Expr\PropertyFetch, $node instanceof Expr\NullsafePropertyFetch, $node instanceof Expr\StaticPropertyFetch => true,
            $node instanceof Expr\ArrayDimFetch => $this->targetsProperty($node->var),
            $node instanceof Expr\List_, $node instanceof Expr\Array_ => array_filter($node->items, fn (?Node\ArrayItem $item): bool => $item !== null && $this->targetsProperty($item->value)) !== [],
            default => false,
        };
    }
}
