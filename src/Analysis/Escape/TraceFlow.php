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

    private UnnamedCalls $calls;

    /**
     * Finds where an object may be taken from a stack.
     *
     * @param CodeUnitData $unit Code obtaining stacks.
     * @param UnnamedCalls $calls Tells which calls of the code may return a stack, or something with one.
     * @return Node|null Expression obtaining the stack that is used so, or null when none is.
     */
    public function reveals(CodeUnitData $unit, UnnamedCalls $calls): ?Node
    {
        $finder = new NodeFinder();
        $nodes = $unit->nodes();
        $this->calls = $calls;
        $source = $finder->findFirst($nodes, fn (Node $node): bool => self::calls($node, self::SOURCES) || $calls->mayReturnAnything($node));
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
        if ($this->variables !== [] && LocalVariables::hiddenAccess($nodes) !== null) {
            return $source;
        }
        foreach ($nodes as $node) {
            if ($this->isRevealed($node, [])) {
                return $source;
            }
        }

        return null;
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
            self::calls($value, self::SOURCES) => [TracePartEnum::Stack->name => TracePartEnum::Stack],
            $this->calls->mayReturnAnything($value) => [TracePartEnum::Content->name => TracePartEnum::Content],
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
     * @param list<Node> $parents Nodes it is in, the closest first.
     * @return bool True when there is one.
     */
    private function isRevealed(Node $node, array $parents): bool
    {
        if ($node instanceof Expr && $this->parts($node) !== [] && !$this->isKept($node, $parents)) {
            return true;
        }
        array_unshift($parents, $node);
        foreach (LocalVariables::compacted($node) ?? [] as $item) {
            if ($this->isRevealed($item, $parents)) {
                return true;
            }
        }
        foreach ($node->getSubNodeNames() as $name) {
            foreach (is_array($node->{$name}) ? $node->{$name} : [$node->{$name}] as $child) {
                if ($child instanceof Node && $this->isRevealed($child, $parents)) {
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
     * @param list<Node> $parents Nodes it is in, the closest first.
     * @return bool True when it does; what is read or yielded is judged on its own.
     */
    private function isKept(Expr $stack, array $parents): bool
    {
        [$parent, $outer] = [...$parents, null, null];
        if (($stack instanceof Expr\CallLike && $stack->isFirstClassCallable()) || ($parent instanceof Expr && in_array($stack, ObjectFlow::yielded($parent), true) && !$parent instanceof Expr\Assign && !$parent instanceof Expr\AssignRef && !$parent instanceof Expr\AssignOp)) {
            return !$stack instanceof Expr\CallLike || !$stack->isFirstClassCallable();
        }

        return match (true) {
            $parent instanceof Stmt\Expression, $parent instanceof Stmt\Unset_, $parent instanceof Expr\Isset_, $parent instanceof Expr\Empty_, $parent instanceof Expr\BooleanNot, $parent instanceof Expr\Cast\Bool_,
            $parent instanceof Stmt\Echo_, $parent instanceof Expr\Print_, $parent instanceof Expr\Cast\Int_, $parent instanceof Expr\Cast\Double, $parent instanceof Expr\Cast\String_, $parent instanceof Node\Scalar\InterpolatedString, $parent instanceof Expr\Instanceof_,
            $parent instanceof Stmt\If_, $parent instanceof Stmt\ElseIf_, $parent instanceof Stmt\While_, $parent instanceof Expr\Ternary => true,
            $parent instanceof Expr\BinaryOp => !$parent instanceof Expr\BinaryOp\Plus && !$parent instanceof Expr\BinaryOp\Pipe,
            $parent instanceof Expr\Assign, $parent instanceof Expr\AssignOp\Coalesce => $parent->var === $stack || ($this->isFunction && $parent->var instanceof Expr\Variable && is_string($parent->var->name)),
            $parent instanceof Expr\ArrayDimFetch => $parent->var === $stack,
            $parent instanceof Node\Param => $parent->var === $stack && !$parent->byRef,
            $parent instanceof Stmt\Foreach_ => !$parent->byRef && $this->isFunction && $parent->valueVar instanceof Expr\Variable && is_string($parent->valueVar->name)
                && ($parent->keyVar === null || ($parent->keyVar instanceof Expr\Variable && is_string($parent->keyVar->name))),
            $parent instanceof Stmt\Return_, $parent instanceof Expr\ArrowFunction => self::isReturnedTyped($parents),
            $parent instanceof Node\Arg => $outer instanceof Expr\FuncCall && !$parent->unpack && $this->keepsArgument($outer),
            default => false,
        };
    }

    /**
     * Tells whether a value is returned as a type that excludes a stack and everything whose type would not tell what it is.
     *
     * @param list<Node> $parents Nodes the value is in.
     * @return bool True when the function declares such a type.
     */
    private static function isReturnedTyped(array $parents): bool
    {
        $function = current(array_filter($parents, static fn (Node $parent): bool => $parent instanceof Node\FunctionLike));

        return $function !== false && $function->getReturnType() !== null && !ClassFamily::isOpen($function->getReturnType());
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
