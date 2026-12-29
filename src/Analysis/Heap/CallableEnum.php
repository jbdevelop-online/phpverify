<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Heap;

use PhpParser\Node;
use PhpParser\Node\Expr;

/**
 * How much the source tells about what an expression used as a callable calls.
 */
enum CallableEnum
{
    /** A function or method named where it stands, by a literal string or `name(...)`. */
    case Named;
    /** A closure written in place. */
    case Written;
    /** A method of an object or class, named where it stands. */
    case Method;
    /** A method whose name is computed, or an array whose items are not certainly in that order. */
    case ComputedMethod;
    /** Null or an array of another size, which PHP does not call. */
    case NotCallable;
    /** Anything else, whose value only the execution shows, and whatever calls a callable it is given in turn. */
    case Computed;

    /**
     * Classifies an expression.
     *
     * @param Node $callable Expression used as a callable.
     * @param int|null $arguments Number of arguments it is called with, or null when that is not known.
     * @return self Kind of callable.
     */
    public static function of(Node $callable, ?int $arguments = null): self
    {
        return match (true) {
            $callable instanceof Node\Scalar\String_ => self::named(CallbackTable::ofFunction($callable->value), $arguments, self::Named),
            $callable instanceof Expr\Closure, $callable instanceof Expr\ArrowFunction => self::Written,
            $callable instanceof Expr\Array_ => self::ofItems(array_values($callable->items), $arguments),
            $callable instanceof Expr\ConstFetch && $callable->name->toLowerString() === 'null' => self::NotCallable,
            $callable instanceof Expr\New_ && !$callable->class instanceof Expr => self::Method,
            $callable instanceof Expr\StaticCall => self::ofStaticCall($callable, $arguments),
            $callable instanceof Expr\CallLike && $callable->isFirstClassCallable() => self::ofClosure($callable, $arguments),
            default => self::Computed,
        };
    }

    /**
     * Classifies a first-class callable of a function or an instance method.
     *
     * @param Expr\CallLike $callable First-class callable.
     * @param int|null $arguments Number of arguments it is called with, if known.
     * @return self Kind of callable.
     */
    private static function ofClosure(Expr\CallLike $callable, ?int $arguments): self
    {
        return match (true) {
            $callable instanceof Expr\FuncCall && !$callable->name instanceof Node\Name => self::of($callable->name, $arguments),
            $callable instanceof Expr\FuncCall => self::named(CallbackTable::ofFunction(InvocationReader::functionName($callable) ?? ''), $arguments, self::Named),
            ($callable instanceof Expr\MethodCall || $callable instanceof Expr\NullsafeMethodCall) && $callable->name instanceof Node\Identifier => self::named(CallbackTable::ofMethod($callable->name->toString()), $arguments, self::Method),
            default => self::ComputedMethod,
        };
    }

    /**
     * Classifies a static call: a first-class callable, a closure that `\Closure::fromCallable()` makes, or a value.
     *
     * @param Expr\StaticCall $call Static call.
     * @param int|null $arguments Number of arguments its value is called with, if known.
     * @return self Kind of callable; `\Closure::fromCallable(...)` makes one of any callable.
     */
    private static function ofStaticCall(Expr\StaticCall $call, ?int $arguments): self
    {
        $isNamed = $call->class instanceof Node\Name && $call->name instanceof Node\Identifier;
        $makes = $isNamed && $call->class->toLowerString() === 'closure' && $call->name->toLowerString() === 'fromcallable';
        if ($call->isFirstClassCallable()) {
            return $isNamed && !$makes ? self::Method : self::Computed;
        }
        $argument = $call->getArgs()[0] ?? null;

        return $makes && $argument !== null && !$argument->unpack ? self::of($argument->value, $arguments) : self::Computed;
    }

    /**
     * Classifies an array.
     *
     * @param list<Node\ArrayItem> $items Its items.
     * @param int|null $arguments Number of arguments it is called with, if known.
     * @return self Kind of callable.
     */
    private static function ofItems(array $items, ?int $arguments): self
    {
        $ordered = array_filter($items, static fn (Node\ArrayItem $item): bool => $item->unpack || $item->key !== null) === [];

        return match (true) {
            !$ordered => self::ComputedMethod,
            count($items) !== 2 => self::NotCallable,
            $items[1]->value instanceof Node\Scalar\String_ => self::named(CallbackTable::ofMethod($items[1]->value->value), $arguments, self::Method),
            default => self::ComputedMethod,
        };
    }

    /**
     * Classifies a function or method by whether it calls one of its arguments.
     *
     * @param int|null $position Position of the callable among its arguments, or null when it calls none.
     * @param int|null $arguments Number of arguments it is called with, if known.
     * @param self $kind Kind of one that calls none.
     * @return self That kind, or computed where a callable is passed.
     */
    private static function named(?int $position, ?int $arguments, self $kind): self
    {
        return $position === null || ($arguments !== null && $arguments <= $position) ? $kind : self::Computed;
    }
}
