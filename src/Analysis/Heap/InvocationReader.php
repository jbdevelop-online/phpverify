<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Heap;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Data\InvocationData;

/**
 * Reads which callables a node makes PHP call, whichever way: `$f($o)`, `$o |> $f`, `call_user_func($f, $o)`,
 * `array_map($f, $objects)` or `new Fiber($f)`.
 */
final class InvocationReader
{
    /**
     * Lists the invocations one node causes.
     *
     * @param Node $node Any name-resolved node; its descendants are not read.
     * @return list<InvocationData> Invocations; empty for calls of functions, classes and methods the source names, unless PHP calls one of their arguments.
     */
    public function read(Node $node): array
    {
        return match (true) {
            $node instanceof Expr\BinaryOp\Pipe => [new InvocationData($node->right, [$node->left])],
            $node instanceof Stmt\Class_ => $node->extends !== null && CallbackTable::ofClass($node->extends->toString()) !== null ? [new InvocationData(null, null)] : [],
            !$node instanceof Expr\CallLike || $node->isFirstClassCallable() => [],
            $node instanceof Expr\FuncCall => $node->name instanceof Node\Name ? $this->ofFunction(self::functionName($node) ?? '', $node->getArgs()) : [new InvocationData($node->name, $this->values($node->getArgs()))],
            $node instanceof Expr\New_ => $node->class instanceof Node\Name ? $this->ofCallback(CallbackTable::ofClass($node->class->toString()), $node->getArgs()) : [],
            $node instanceof Expr\MethodCall, $node instanceof Expr\NullsafeMethodCall => $node->name instanceof Node\Identifier ? $this->ofCallback(CallbackTable::ofMethod($node->name->toString()), $node->getArgs()) : [],
            default => [],
        };
    }

    /**
     * Returns the name of the function of PHP a call may invoke.
     *
     * @param Expr\FuncCall $call Name-resolved call.
     * @return string|null Lower-case name; null where the name is computed or that of a function in a namespace.
     */
    public static function functionName(Expr\FuncCall $call): ?string
    {
        return $call->name instanceof Node\Name && count($call->name->getParts()) === 1 ? $call->name->toLowerString() : null;
    }

    /**
     * Reads the invocation caused by a function of PHP.
     *
     * @param string $function Lower-case function name.
     * @param array<Node\Arg> $arguments Its arguments.
     * @return list<InvocationData> At most one; empty also where the function is given no callable or gives it no values but keys.
     */
    private function ofFunction(string $function, array $arguments): array
    {
        $values = $this->values($arguments);
        if ($values === null) {
            return $this->ofCallback(CallbackTable::ofFunction($function), $arguments);
        }
        $position = CallbackTable::ofFunction($function);
        $callable = $position === null ? null : $values[$position < 0 ? count($values) + $position : $position] ?? null;
        if ($callable === null) {
            return [];
        }
        $elements = $values[0];
        $passed = match ($function) {
            'call_user_func', 'forward_static_call', 'array_map', 'register_shutdown_function', 'register_tick_function' => array_slice($values, 1),
            'call_user_func_array', 'forward_static_call_array' => isset($values[1]) ? $this->items($values[1]) : [],
            'iterator_apply' => isset($values[2]) ? $this->items($values[2]) : [],
            'usort', 'uasort' => [$elements, $elements],
            'array_reduce' => [$values[2] ?? $elements, $elements],
            'array_filter' => $this->filtered($elements, $values[2] ?? null),
            'array_find', 'array_find_key', 'array_any', 'array_all' => [$elements, null],
            default => null,
        };

        return $function === 'array_filter' && $passed === [null] ? [] : [new InvocationData($callable, $passed)];
    }

    /**
     * Lists what array_filter() passes to its callback.
     *
     * @param Expr $elements Filtered array.
     * @param Expr|null $mode Third argument, if any.
     * @return list<Expr|null> The element, the key, or both where the mode is not certain.
     */
    private function filtered(Expr $elements, ?Expr $mode): array
    {
        return match (true) {
            $mode === null => [$elements],
            $mode instanceof Expr\ConstFetch && $mode->name->toLowerString() === 'array_filter_use_key' => [null],
            default => [$elements, null],
        };
    }

    /**
     * Reads an invocation whose values the source does not show.
     *
     * @param int|null $position Position of the callable, or null when none is called.
     * @param array<Node\Arg> $arguments Arguments containing it.
     * @return list<InvocationData> At most one, whose callable is unknown where an unpacked argument may be or replace it.
     */
    private function ofCallback(?int $position, array $arguments): array
    {
        if ($position === null) {
            return [];
        }
        foreach ($arguments as $index => $argument) {
            if ($argument->name?->toString() === 'callback') {
                return [new InvocationData($argument->value, null)];
            }
            if ($argument->unpack || $position < 0) {
                return [new InvocationData(null, null)];
            }
            if ($index === $position && $argument->name === null) {
                return [new InvocationData($argument->value, null)];
            }
        }

        return [];
    }

    /**
     * Lists the values of arguments whose positions the source shows.
     *
     * @param array<Node\Arg> $arguments Arguments of a call.
     * @return list<Expr>|null Values in order; null when one is named or unpacked.
     */
    private function values(array $arguments): ?array
    {
        $uncertain = array_filter($arguments, static fn (Node\Arg $argument): bool => $argument->unpack || $argument->name !== null) !== [];

        return $uncertain ? null : array_values(array_map(static fn (Node\Arg $argument): Expr => $argument->value, $arguments));
    }

    /**
     * Lists the items of an array written in place.
     *
     * @param Expr $array Array of arguments.
     * @return list<Expr>|null Values in order; null for any other expression and where an item has a key or is unpacked.
     */
    private function items(Expr $array): ?array
    {
        if (!$array instanceof Expr\Array_ || array_filter($array->items, static fn (Node\ArrayItem $item): bool => $item->key !== null || $item->unpack) !== []) {
            return null;
        }

        return array_values(array_map(static fn (Node\ArrayItem $item): Expr => $item->value, $array->items));
    }
}
