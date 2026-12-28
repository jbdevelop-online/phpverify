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
     * @return bool True for property writes, unsets, references, functions returning one, by-reference iteration, destructuring and array elements, properties passed to calls, array_walk, closures, eval, include and require.
     */
    protected function isWrite(Node $node): bool
    {
        return match (true) {
            $node instanceof Expr\Assign, $node instanceof Expr\AssignOp, $node instanceof Expr\AssignRef => $this->targetsProperty($node->var) || (($node instanceof Expr\AssignRef || $this->bindsReference($node->var)) && $this->targetsProperty($node->expr)),
            $node instanceof Expr\PreInc, $node instanceof Expr\PostInc, $node instanceof Expr\PreDec, $node instanceof Expr\PostDec => $this->targetsProperty($node->var),
            $node instanceof Stmt\Unset_ => array_filter($node->vars, $this->targetsProperty(...)) !== [],
            $node instanceof Stmt\Foreach_ => $this->targetsProperty($node->valueVar) || ($node->keyVar !== null && $this->targetsProperty($node->keyVar)) || $node->byRef || $this->bindsReference($node->valueVar),
            $node instanceof Expr\FuncCall && $this->walks($node) => true,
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
     * Tells whether a call passes the properties of an object to a callback by reference.
     *
     * @param Expr\FuncCall $call Function call.
     * @return bool True for array_walk() and array_walk_recursive(), whose argument may be an object.
     */
    private function walks(Expr\FuncCall $call): bool
    {
        return $call->name instanceof Node\Name && in_array(strtolower($call->name->getLast()), ['array_walk', 'array_walk_recursive'], true);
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
