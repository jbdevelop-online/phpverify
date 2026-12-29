<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Escape;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PHPVerify\Analysis\Escape\Data\CodeUnitData;
use PHPVerify\Analysis\Heap\InvocationReader;

/**
 * Follows call stacks, which hold the objects and arguments of the running calls, through the local variables of a function.
 *
 * Counting a stack or reading the file, line or function of a call reveals no object. A stack, a call in one or anything
 * else read from it that leaves the local variables may.
 */
final class TraceFlow
{
    /** Functions and methods returning a stack. */
    public const array SOURCES = ['debug_backtrace', 'gettrace'];

    /** What a call in a stack is described by without naming a class or giving an object. */
    private const array PLAIN_KEYS = ['file', 'line', 'function', 'type'];

    /** Functions telling something about an array without giving its elements. */
    private const array MEASURING = ['count', 'sizeof', 'is_array', 'array_keys', 'array_key_first', 'array_key_last', 'array_key_exists'];

    /** Functions returning elements of the array that is their first argument. */
    private const array SELECTING = ['array_slice', 'array_reverse', 'array_values', 'array_shift', 'array_pop', 'end', 'reset', 'current'];

    /** @var array<string, true> Local variables that may hold a stack or a part of one. */
    private array $variables = [];

    private bool $isFunction = true;

    /**
     * Finds where an object may be taken from a stack.
     *
     * @param CodeUnitData $unit Code obtaining stacks.
     * @return Node|null Expression obtaining the stack that is used so, or null when none is.
     */
    public function reveals(CodeUnitData $unit): ?Node
    {
        $finder = new NodeFinder();
        $nodes = $unit->nodes();
        $source = $finder->findFirst($nodes, self::obtains(...));
        if ($source === null) {
            return null;
        }
        $this->isFunction = $unit->isFunction;
        $this->variables = [];
        $writes = [];
        foreach ($finder->findInstanceOf($nodes, Node::class) as $node) {
            if ($node instanceof Expr\Assign || $node instanceof Expr\AssignOp\Coalesce) {
                $writes[] = [$node->var, $node->expr];
            } elseif ($node instanceof Stmt\Foreach_) {
                $writes[] = [$node->valueVar, $node->expr];
            }
        }
        do {
            $known = count($this->variables);
            foreach ($writes as [$variable, $value]) {
                $this->variables += $variable instanceof Expr\Variable && is_string($variable->name) && $this->isStack($value) ? [$variable->name => true] : [];
            }
        } while (count($this->variables) > $known);
        if ($this->variables !== [] && ObjectFlow::hiddenAccess($nodes) !== null) {
            return $source;
        }
        foreach ($nodes as $node) {
            if ($this->isRevealed($node, null, null)) {
                return $source;
            }
        }

        return null;
    }

    /**
     * Tells whether a node obtains a stack.
     *
     * @param Node $node Any node.
     * @return bool True for a call of one of the sources, or a closure of one.
     */
    private static function obtains(Node $node): bool
    {
        return match (true) {
            $node instanceof Expr\FuncCall => $node->name instanceof Node\Name && in_array(strtolower($node->name->getLast()), self::SOURCES, true),
            $node instanceof Expr\MethodCall, $node instanceof Expr\NullsafeMethodCall => $node->name instanceof Node\Identifier && in_array($node->name->toLowerString(), self::SOURCES, true),
            default => false,
        };
    }

    /**
     * Tells whether a value may be a stack or a part of one that may hold objects.
     *
     * @param Expr $value Expression.
     * @return bool True when it may.
     */
    private function isStack(Expr $value): bool
    {
        return match (true) {
            self::obtains($value) => true,
            $value instanceof Expr\Variable => is_string($value->name) && isset($this->variables[$value->name]),
            $value instanceof Expr\ArrayDimFetch => $this->isStack($value->var) && !($value->dim instanceof Node\Scalar\String_ && in_array($value->dim->value, self::PLAIN_KEYS, true)),
            $value instanceof Expr\FuncCall && in_array(InvocationReader::functionName($value), self::SELECTING, true) && !$value->isFirstClassCallable() => array_filter($value->getArgs(), fn (Node\Arg $argument): bool => $this->isStack($argument->value)) !== [],
            default => array_filter(ObjectFlow::yielded($value), $this->isStack(...)) !== [],
        };
    }

    /**
     * Looks for a stack that leaves the local variables in a node and everything in it.
     *
     * @param Node $node Node.
     * @param Node|null $parent Node it is in.
     * @param Node|null $outer Node that one is in.
     * @return bool True when there is one.
     */
    private function isRevealed(Node $node, ?Node $parent, ?Node $outer): bool
    {
        if ($node instanceof Expr && $this->isStack($node) && !$this->isKept($node, $parent, $outer)) {
            return true;
        }
        foreach ($node->getSubNodeNames() as $name) {
            foreach (is_array($node->{$name}) ? $node->{$name} : [$node->{$name}] as $child) {
                if ($child instanceof Node && $this->isRevealed($child, $node, $parent)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Tells whether the place of a stack only measures it, reads a part of it or keeps it in a local variable.
     *
     * @param Expr $stack Stack or part of one.
     * @param Node|null $parent Node it is in.
     * @param Node|null $outer Node that one is in.
     * @return bool True when it does; what is read or yielded is judged on its own.
     */
    private function isKept(Expr $stack, ?Node $parent, ?Node $outer): bool
    {
        if (($stack instanceof Expr\CallLike && $stack->isFirstClassCallable()) || ($parent instanceof Expr && in_array($stack, ObjectFlow::yielded($parent), true) && !$parent instanceof Expr\Assign && !$parent instanceof Expr\AssignRef && !$parent instanceof Expr\AssignOp)) {
            return !$stack instanceof Expr\CallLike || !$stack->isFirstClassCallable();
        }

        return match (true) {
            $parent instanceof Stmt\Expression, $parent instanceof Stmt\Unset_, $parent instanceof Expr\Isset_, $parent instanceof Expr\Empty_, $parent instanceof Expr\BooleanNot, $parent instanceof Expr\Cast\Bool_,
            $parent instanceof Stmt\If_, $parent instanceof Stmt\ElseIf_, $parent instanceof Stmt\While_, $parent instanceof Expr\Ternary => true,
            $parent instanceof Expr\BinaryOp => !$parent instanceof Expr\BinaryOp\Plus,
            $parent instanceof Expr\Assign, $parent instanceof Expr\AssignOp\Coalesce => $parent->var === $stack || ($this->isFunction && $parent->var instanceof Expr\Variable && is_string($parent->var->name)),
            $parent instanceof Expr\ArrayDimFetch => $parent->var === $stack,
            $parent instanceof Stmt\Foreach_ => !$parent->byRef && $this->isFunction && $parent->valueVar instanceof Expr\Variable && is_string($parent->valueVar->name),
            $parent instanceof Node\Arg => $outer instanceof Expr\FuncCall && !$parent->unpack && $this->keepsArgument($outer),
            default => false,
        };
    }

    /**
     * Tells whether a call given a stack returns at most what is judged on its own.
     *
     * @param Expr\FuncCall $call Call.
     * @return bool True for functions measuring an array, selecting its elements or one plain column of them.
     */
    private function keepsArgument(Expr\FuncCall $call): bool
    {
        $name = InvocationReader::functionName($call);
        $column = $name === 'array_column' && count($call->getArgs()) === 2 ? $call->getArgs()[1]->value : null;

        return in_array($name, self::MEASURING, true) || in_array($name, self::SELECTING, true) || ($column instanceof Node\Scalar\String_ && in_array($column->value, self::PLAIN_KEYS, true));
    }
}
