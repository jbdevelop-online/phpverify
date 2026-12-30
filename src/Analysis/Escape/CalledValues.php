<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Escape;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;
use PHPVerify\Analysis\Data\InvocationData;

/**
 * The parameters and properties whose values the source calls, directly or after handing them on.
 *
 * A value handed on is followed through local variables, properties and parameters by their names, whatever object they
 * belong to. An element of an array counts as the array.
 */
final class CalledValues
{
    /** Name that all closures go by, which no function has. */
    public const string CLOSURE = '{closure}';

    /** Types a parameter may declare that admit the name of a function, or an array with one. */
    private const array NAMING = ['string', 'callable', 'mixed', 'array', 'iterable'];

    /** @var array<string, array<int, true>> Positions of called parameters, by lower-case name of the function without namespace. */
    private array $parameters = [];

    /** @var array<string, true> */
    private array $properties = [];

    /** @var array<string, array<int, list<array{string, int|null}>>> Where functions hand parameters on: the name of a function with a position, null if it is not known, or that of a property after a dollar sign. */
    private array $handed = [];

    private bool $isFollowed = true;

    /**
     * Records what a function, or code outside of functions, calls and hands on.
     *
     * @param string $function Lower-case name without namespace, or an empty string.
     * @param list<Node\Param> $parameters Its parameters.
     * @param list<Node> $nodes All nodes in it.
     * @param list<InvocationData> $invocations What these make PHP call.
     */
    public function add(string $function, array $parameters, array $nodes, array $invocations): void
    {
        $this->isFollowed = false;
        $called = [];
        foreach ($invocations as $invocation) {
            $name = $invocation->callable === null ? '' : self::name($invocation->callable);
            if (str_starts_with($name, '$')) {
                $this->properties[substr($name, 1)] = true;
            } elseif ($name !== '') {
                $called[$name] = true;
            }
        }
        $given = [];
        $closures = array_filter($nodes, static fn (Node $node): bool => $node instanceof Expr\Closure || $node instanceof Expr\ArrowFunction);
        foreach ([[$function, $parameters], ...array_map(static fn (Node $closure): array => [self::CLOSURE, array_values($closure->getParams())], $closures)] as [$owner, $received]) {
            foreach (array_filter($received, self::mayName(...)) as $position => $parameter) {
                $given[] = [$owner, $position, $parameter];
            }
        }
        $targets = $given === [] ? [] : self::targets($nodes);
        foreach ($given as [$function, $position, $parameter]) {
            $name = self::name($parameter->var);
            $reached = [$name => true];
            $handed = $parameter->isPromoted() ? [["\${$name}", null]] : [];
            for ($pending = [$name]; $pending !== [];) {
                foreach ($targets[array_pop($pending)] ?? [] as $target) {
                    if ($target[1] !== null || str_starts_with($target[0], '$') || str_ends_with($target[0], '(')) {
                        $handed[] = [rtrim($target[0], '('), $target[1]];
                    } elseif (!isset($reached[$target[0]])) {
                        $reached[$target[0]] = true;
                        $pending[] = $target[0];
                    }
                }
            }
            if (array_intersect_key($reached, $called) !== []) {
                $this->parameters[$function][$position] = true;
            } elseif ($handed !== []) {
                $this->handed[$function][$position] = [...$this->handed[$function][$position] ?? [], ...$handed];
            }
        }
    }

    /** @return array<string, array<int, true>> Positions of the parameters that functions and methods call, by lower-case name without namespace. */
    public function parameters(): array
    {
        while (!$this->isFollowed) {
            $this->isFollowed = true;
            foreach ($this->handed as $function => $positions) {
                foreach ($positions as $position => $targets) {
                    if (array_filter($targets, $this->isCalled(...)) !== []) {
                        $this->parameters[$function][$position] = true;
                        unset($this->handed[$function][$position]);
                        $this->isFollowed = false;
                    }
                }
            }
        }

        return $this->parameters;
    }

    /** @return array<string, true> Names of the properties whose values the code calls. */
    public function properties(): array
    {
        return $this->properties;
    }

    /**
     * Names what holds a value.
     *
     * @param Node $value Expression.
     * @return string Name of a variable, that of a property after a dollar sign, or an empty string for anything else.
     */
    public static function name(Node $value): string
    {
        while ($value instanceof Expr\ArrayDimFetch) {
            $value = $value->var;
        }

        return match (true) {
            $value instanceof Expr\Variable && is_string($value->name) => $value->name,
            ($value instanceof Expr\PropertyFetch || $value instanceof Expr\NullsafePropertyFetch || $value instanceof Expr\StaticPropertyFetch) && $value->name instanceof Node\Identifier => "\${$value->name->toString()}",
            default => '',
        };
    }

    /**
     * Names what an assignment or loop gives a value.
     *
     * @param Node $target Target.
     * @return list<string> Names as name() gives them, for a list those of all its items.
     */
    public static function names(Node $target): array
    {
        if ($target instanceof Expr\List_ || $target instanceof Expr\Array_) {
            return array_merge(...array_map(static fn (?Node\ArrayItem $item): array => $item === null ? [] : self::names($item->value), array_values($target->items)));
        }

        return self::name($target) === '' ? [] : [self::name($target)];
    }

    /**
     * Names what a call runs.
     *
     * @param Node $call Any node.
     * @return string Lower-case name of the function or method without namespace, or an empty string for a computed one and for other nodes.
     */
    public static function called(Node $call): string
    {
        return match (true) {
            !$call instanceof Expr\CallLike || $call->isFirstClassCallable() => '',
            $call instanceof Expr\New_ => '__construct',
            $call instanceof Expr\FuncCall => $call->name instanceof Node\Name ? strtolower($call->name->getLast()) : '',
            $call instanceof Expr\MethodCall, $call instanceof Expr\NullsafeMethodCall, $call instanceof Expr\StaticCall => $call->name instanceof Node\Identifier ? $call->name->toLowerString() : '',
            default => '',
        };
    }

    /**
     * Tells whether a parameter receives a value that code calls.
     *
     * @param string $function Lower-case name of the function or method.
     * @param int $position Position of the argument.
     * @param Node\Arg $argument Argument.
     * @return bool True for the position, and for any named or unpacked argument if some parameter is called.
     */
    public function receives(string $function, int $position, Node\Arg $argument): bool
    {
        return $this->isCalled([$function, $argument->name === null && !$argument->unpack ? $position : null]);
    }

    /**
     * Tells whether a value handed on is called.
     *
     * @param array{string, int|null} $target Function and position, or property.
     * @return bool True when it is.
     */
    private function isCalled(array $target): bool
    {
        [$name, $position] = $target;

        return str_starts_with($name, '$') ? isset($this->properties[substr($name, 1)]) : ($position === null ? isset($this->parameters[$name]) : isset($this->parameters[$name][$position]));
    }

    /**
     * Tells whether a parameter may be given the name of a function.
     *
     * @param Node\Param $parameter Parameter.
     * @return bool False when its declared type excludes one.
     */
    private static function mayName(Node\Param $parameter): bool
    {
        return $parameter->type === null || (new NodeFinder())->findFirst([$parameter->type], static fn (Node $type): bool => $type instanceof Node\Identifier && in_array($type->toLowerString(), self::NAMING, true)) !== null;
    }

    /**
     * Lists where code hands the values of variables on.
     *
     * @param list<Node> $nodes All nodes of the code.
     * @return array<string, list<array{string, int|null}>> Variables, properties after a dollar sign and functions before a parenthesis, by the name of the variable.
     */
    private static function targets(array $nodes): array
    {
        $targets = [];
        foreach ($nodes as $node) {
            $given = [];
            if ($node instanceof Expr\Assign || $node instanceof Expr\AssignRef || $node instanceof Expr\AssignOp\Coalesce) {
                $given = array_map(static fn (string $name): array => [$node->expr, [$name, null]], self::names($node->var));
            } elseif ($node instanceof Node\Stmt\Foreach_) {
                $given = array_map(static fn (string $name): array => [$node->expr, [$name, null]], self::names($node->valueVar));
            } elseif (self::called($node) !== '') {
                foreach (array_values($node->getArgs()) as $position => $argument) {
                    $given[] = [$argument->value, [self::called($node) . '(', $argument->name === null && !$argument->unpack ? $position : null]];
                }
            }
            foreach ($given as [$value, $target]) {
                foreach (self::sources($value) as $variable) {
                    $targets[$variable][] = $target;
                }
            }
        }

        return $targets;
    }

    /**
     * Lists the variables of which one gives an expression its value or an element of it.
     *
     * @param Expr $value Expression.
     * @return list<string> Names.
     */
    private static function sources(Expr $value): array
    {
        $yielded = $value instanceof Expr\Array_ ? array_map(static fn (Node\ArrayItem $item): Expr => $item->value, $value->items) : ObjectFlow::yielded($value);
        $name = self::name($value);

        return $yielded !== [] ? array_merge(...array_map(self::sources(...), array_values($yielded))) : ($name === '' || str_starts_with($name, '$') ? [] : [$name]);
    }
}
