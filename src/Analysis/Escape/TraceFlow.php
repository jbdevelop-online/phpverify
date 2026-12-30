<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Escape;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PHPVerify\Analysis\Escape\Data\CodeUnitData;
use PHPVerify\Analysis\Escape\Enum\TracePartEnum;
use PHPVerify\Analysis\Heap\InvocationReader;

/**
 * Follows call stacks, which hold the objects and arguments of the running calls, through the local variables of a function.
 *
 * Counting a stack or reading the file, line or function of a call reveals no object. A stack, a call in one or anything
 * else read from it that leaves the local variables may. What is read depends on what it is read from, so every value is
 * followed as the parts of a stack that it may be.
 */
final class TraceFlow
{
    /** Functions and methods returning a stack. */
    public const array SOURCES = ['debug_backtrace', 'gettrace'];

    /** Functions telling something about an array without giving its elements. */
    private const array MEASURING = ['count', 'sizeof', 'is_array', 'array_keys', 'array_key_first', 'array_key_last', 'array_key_exists'];

    /** Functions returning the array that is their first argument with fewer elements or in another order. */
    private const array SELECTING = ['array_slice', 'array_reverse', 'array_values'];

    /** Functions returning an element of the array that is their first argument. */
    private const array READING = ['array_shift', 'array_pop', 'end', 'reset', 'current'];

    /** @var array<string, array<string, TracePartEnum>> Parts of a stack that local variables may be, by the name of the variable and of the part. */
    private array $variables = [];

    private bool $isFunction = true;

    private ComputedName $names;

    /**
     * Finds where an object may be taken from a stack.
     *
     * @param CodeUnitData $unit Code obtaining stacks.
     * @param ComputedName $names Tells which names the code puts together.
     * @return Node|null Expression obtaining the stack that is used so, or null when none is.
     */
    public function reveals(CodeUnitData $unit, ComputedName $names): ?Node
    {
        $finder = new NodeFinder();
        $nodes = $unit->nodes();
        $this->names = $names;
        $source = $finder->findFirst($nodes, $this->isSource(...));
        if ($source === null) {
            return null;
        }
        $this->isFunction = $unit->isFunction;
        $this->variables = [];
        $assignments = $loops = [];
        foreach ($finder->findInstanceOf($nodes, Node::class) as $node) {
            if ($node instanceof Expr\Assign || $node instanceof Expr\AssignOp\Coalesce) {
                $assignments[] = $node;
            } elseif ($node instanceof Stmt\Foreach_) {
                $loops[] = $node;
            }
        }
        do {
            $known = count($this->variables, COUNT_RECURSIVE);
            foreach ($assignments as $assignment) {
                $this->declare($assignment->var, $this->parts($assignment->expr));
            }
            foreach ($loops as $loop) {
                $parts = $this->parts($loop->expr);
                $this->declare($loop->valueVar, self::each($parts, static fn (TracePartEnum $part): ?TracePartEnum => $part->element()));
                $this->declare($loop->keyVar, self::each($parts, static fn (TracePartEnum $part): ?TracePartEnum => $part->key()));
            }
        } while (count($this->variables, COUNT_RECURSIVE) > $known);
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
     * Tells whether a node may return a stack.
     *
     * @param Node $node Any node.
     * @return bool True for a call of a function or method doing so, also by a name that the code puts together.
     */
    private function isSource(Node $node): bool
    {
        if (self::calls($node, self::SOURCES)) {
            return true;
        }
        $called = self::isFollowed($node) ? ($node->name instanceof Expr ? $node->name : ($node->getArgs()[0] ?? null)?->value) : null;

        return $called !== null && $this->names->mayBe($called, self::SOURCES);
    }

    /**
     * Tells whether a node calls a function by a value and returns what this function returns.
     *
     * @param Node $node Any node.
     * @return bool True for `$function()` and `call_user_func($function)`.
     */
    public static function isFollowed(Node $node): bool
    {
        return $node instanceof Expr\FuncCall && !$node->isFirstClassCallable()
            && ($node->name instanceof Expr || in_array(self::functionOfPhp($node), ['call_user_func', 'call_user_func_array'], true));
    }

    /**
     * Tells whether a node calls a function or method by one of some names, or makes a closure of it.
     *
     * @param Node $node Any node.
     * @param list<string> $names Lower-case names.
     * @return bool True for one written in the code, as a method also with `parent::` or the name of a class.
     */
    public static function calls(Node $node, array $names): bool
    {
        return match (true) {
            $node instanceof Expr\FuncCall => $node->name instanceof Node\Name && in_array(strtolower($node->name->getLast()), $names, true),
            $node instanceof Expr\MethodCall, $node instanceof Expr\NullsafeMethodCall, $node instanceof Expr\StaticCall => $node->name instanceof Node\Identifier && in_array($node->name->toLowerString(), $names, true),
            default => false,
        };
    }

    /**
     * Records what a variable may be.
     *
     * @param Expr|null $variable Target of an assignment or loop.
     * @param array<string, TracePartEnum> $parts Parts of a stack, by name.
     */
    private function declare(?Expr $variable, array $parts): void
    {
        if ($parts !== [] && $variable instanceof Expr\Variable && is_string($variable->name)) {
            $this->variables[$variable->name] = [...$this->variables[$variable->name] ?? [], ...$parts];
        }
    }

    /**
     * Tells which parts of a stack a value may be.
     *
     * @param Expr $value Expression.
     * @return array<string, TracePartEnum> Parts by name; none for a value that reveals no object.
     */
    private function parts(Expr $value): array
    {
        return match (true) {
            $this->isSource($value) => [TracePartEnum::Stack->name => TracePartEnum::Stack],
            $value instanceof Expr\Variable => is_string($value->name) ? $this->variables[$value->name] ?? [] : [],
            $value instanceof Expr\ArrayDimFetch => self::each($this->parts($value->var), static fn (TracePartEnum $part): ?TracePartEnum => $part->element(self::text($value->dim))),
            $value instanceof Expr\FuncCall => $this->partsOfResult($value),
            default => array_merge(...array_map($this->parts(...), ObjectFlow::yielded($value))),
        };
    }

    /**
     * Tells which parts of a stack a function returns that is given some.
     *
     * @param Expr\FuncCall $call Call.
     * @return array<string, TracePartEnum> Parts by name; none for a function that is not known to return any.
     */
    private function partsOfResult(Expr\FuncCall $call): array
    {
        $name = self::functionOfPhp($call);
        if ($call->isFirstClassCallable() || !in_array($name, [...self::SELECTING, ...self::READING, 'array_column'], true)) {
            return [];
        }
        $given = array_merge(...array_map(fn (Node\Arg $argument): array => $this->parts($argument->value), $call->getArgs()));

        return match (true) {
            in_array($name, self::SELECTING, true) => $given,
            in_array($name, self::READING, true) => self::each($given, static fn (TracePartEnum $part): ?TracePartEnum => $part->element()),
            default => self::each($given, static fn (TracePartEnum $part): ?TracePartEnum => $part->element()?->element(self::text(($call->getArgs()[1] ?? null)?->value))),
        };
    }

    /**
     * Names the function of PHP that a call certainly invokes.
     *
     * @param Expr\FuncCall $call Call, whose name is fully qualified once it is known that its namespace declares no such function.
     * @return string|null Lower-case name, or null when the call may invoke a function of the application.
     */
    private static function functionOfPhp(Expr\FuncCall $call): ?string
    {
        return $call->name instanceof Node\Name\FullyQualified ? InvocationReader::functionName($call) : null;
    }

    /**
     * Converts parts of a stack.
     *
     * @param array<string, TracePartEnum> $parts Parts by name.
     * @param \Closure(TracePartEnum): (TracePartEnum|null) $convert Returns what a part becomes, or null when it reveals no object.
     * @return array<string, TracePartEnum> Parts by name.
     */
    private static function each(array $parts, \Closure $convert): array
    {
        return array_column(array_filter(array_map($convert, array_values($parts))), null, 'name');
    }

    /**
     * Returns the text of a literal string.
     *
     * @param Node|null $value Expression.
     * @return string|null Text, or null for anything else.
     */
    private static function text(?Node $value): ?string
    {
        return $value instanceof Node\Scalar\String_ ? $value->value : null;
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
        if ($node instanceof Expr && $this->parts($node) !== [] && !$this->isKept($node, $parent, $outer)) {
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
            $parent instanceof Expr\BinaryOp => !$parent instanceof Expr\BinaryOp\Plus && !$parent instanceof Expr\BinaryOp\Pipe,
            $parent instanceof Expr\Assign, $parent instanceof Expr\AssignOp\Coalesce => $parent->var === $stack || ($this->isFunction && $parent->var instanceof Expr\Variable && is_string($parent->var->name)),
            $parent instanceof Expr\ArrayDimFetch => $parent->var === $stack,
            $parent instanceof Node\Param => $parent->var === $stack && !$parent->byRef,
            $parent instanceof Stmt\Foreach_ => !$parent->byRef && $this->isFunction && $parent->valueVar instanceof Expr\Variable && is_string($parent->valueVar->name)
                && ($parent->keyVar === null || ($parent->keyVar instanceof Expr\Variable && is_string($parent->keyVar->name))),
            $parent instanceof Node\Arg => $outer instanceof Expr\FuncCall && !$parent->unpack && $this->keepsArgument($outer),
            default => false,
        };
    }

    /**
     * Tells whether a call given a stack returns at most what is judged on its own.
     *
     * @param Expr\FuncCall $call Call.
     * @return bool True for functions measuring an array, selecting its elements or a column of them.
     */
    private function keepsArgument(Expr\FuncCall $call): bool
    {
        $name = self::functionOfPhp($call);
        $isPositional = array_filter($call->getArgs(), static fn (Node\Arg $argument): bool => $argument->name !== null || $argument->unpack) === [];

        return in_array($name, [...self::MEASURING, ...self::SELECTING, ...self::READING], true) || ($name === 'array_column' && $isPositional);
    }
}
