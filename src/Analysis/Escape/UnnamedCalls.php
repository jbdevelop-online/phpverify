<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Escape;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PHPVerify\Analysis\Data\InvocationData;
use PHPVerify\Analysis\Escape\Data\CodeUnitData;
use PHPVerify\Analysis\Escape\Data\MemberData;
use PHPVerify\Analysis\Heap\CallableEnum;
use PHPVerify\Analysis\Heap\CallableVariableScanner;
use PHPVerify\Analysis\Heap\CallbackTable;
use PHPVerify\Analysis\Heap\InvocationReader;

/**
 * Finds the calls of a unit that may run any function of PHP, also one returning a call stack.
 *
 * What a call runs is known only where the unit shows it: a callable named or written in place, an object by its declared
 * type, or a text whose literal parts no such function has. Every other callable may name any function, wherever its
 * value comes from. An object names none, and making a closure of an unknown callable is found where it happens.
 */
final class UnnamedCalls
{
    /** @var array<string, list<Expr|null>> What each variable may be, by name; null for a value the unit does not show. */
    private array $values = [];

    /** @var array<string, true> Variables whose values are being judged. */
    private array $judged = [];

    /** @var array<int, true> Variables by object id that are `$this` in a closure or nested class, where it may be another object. */
    private array $rebound = [];

    /**
     * @param CodeUnitData $unit Unit.
     * @param SourceCode $source Source it belongs to.
     * @param list<string> $revealing Lower-case names of the functions and methods that matter.
     * @param bool $reflects Whether the source may use reflection, whose methods can then be called by a computed name.
     * @param InvocationReader $invocations Reader of the callables a node makes PHP call.
     * @param CallableVariableScanner $closures Tells where code makes a closure of a callable it does not name.
     */
    public function __construct(private readonly CodeUnitData $unit, private readonly SourceCode $source, private readonly array $revealing, private readonly bool $reflects, private readonly InvocationReader $invocations = new InvocationReader(), private readonly CallableVariableScanner $closures = new CallableVariableScanner())
    {
        $nodes = $unit->nodes();
        $isHidden = !$unit->isFunction || LocalVariables::hiddenAccess($nodes) !== null;
        $uses = [];
        foreach ((new NodeFinder())->findInstanceOf($nodes, Node::class) as $node) {
            if ($node instanceof Expr\Variable && is_string($node->name)) {
                $uses[$node->name] = ($uses[$node->name] ?? 0) + 1;
            }
            if ($node instanceof Expr\Closure || $node instanceof Expr\ArrowFunction || $node instanceof Stmt\ClassLike) {
                $this->rebound += array_fill_keys(array_map(spl_object_id(...), (new NodeFinder())->findInstanceOf([$node], Expr\Variable::class)), true);
            }
            foreach ($this->harmlessUses($node) as $variable) {
                $uses[$variable->name] = ($uses[$variable->name] ?? 0) - 1;
            }
            if (($node instanceof Expr\Assign || $node instanceof Expr\AssignOp\Coalesce) && $node->var instanceof Expr\Variable && is_string($node->var->name)) {
                $this->values[$node->var->name][] = $node->expr;
            } elseif ($node instanceof Node\Param && $node->var instanceof Expr\Variable && is_string($node->var->name)) {
                $this->values[$node->var->name][] = self::isObject($node->type) ? new Expr\Closure() : null;
            }
        }
        foreach ($uses as $name => $count) {
            if ($isHidden || $count > 0) {
                $this->values[$name] = [null];
            }
        }
    }

    /**
     * Tells whether a node yields what a call returns that may run any function.
     *
     * @param Node $node Any node.
     * @return bool False also where PHP uses the result of a callback itself, as usort() does.
     */
    public function mayReturnAnything(Node $node): bool
    {
        if (($node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall || $node instanceof Expr\StaticCall) && !$node->isFirstClassCallable() && $this->reflects) {
            $isInvoked = $node->name instanceof Node\Identifier && in_array($node->name->toLowerString(), ['invoke', 'invokeargs'], true);
            if ($isInvoked || ($node->name instanceof Expr && !$this->isOwn($node) && $this->mayName($node->name))) {
                return true;
            }
        }
        $isReturned = $node instanceof Expr && !($node instanceof Expr\FuncCall && $node->name instanceof Node\Name && !CallbackTable::returnsResult($node->name->toString()));

        return $isReturned && array_filter($this->invocations->read($node), fn (InvocationData $invocation): bool => $invocation->callable === null || ($invocation->kind() !== CallableEnum::Named && !$this->isKnown($invocation->callable))) !== [];
    }

    /**
     * Tells whether a node makes a closure that may run any function.
     *
     * @param Node $node Any node.
     * @return bool True for one of a callable that is not known.
     */
    public function makesClosure(Node $node): bool
    {
        return $this->closures->makesUnresolvedClosure($node) && !($node instanceof Expr && $this->isKnown($node));
    }

    /**
     * Tells whether a method may be one that matters.
     *
     * @param Node $name Name in a call, written or computed.
     * @param list<string> $names Lower-case names that matter.
     * @return bool False for a written name, and for a text whose literal parts are in none of the names.
     */
    public static function mayCall(Node $name, array $names): bool
    {
        return $name instanceof Expr && self::matches(self::parts($name), $names);
    }

    /**
     * Tells whether the code shows that a callable is no function that matters.
     *
     * @param Expr $callable Callable.
     * @return bool True for one that is named or written in place, an object, or a text that excludes such functions.
     */
    private function isKnown(Expr $callable): bool
    {
        $yielded = ObjectFlow::yielded($callable);
        if ($yielded !== []) {
            return array_filter($yielded, fn (Expr $result): bool => !$this->isKnown($result)) === [];
        }
        if ($callable instanceof Expr\Variable) {
            return is_string($callable->name) && $this->isVariableKnown($callable->name);
        }
        if ($callable instanceof Expr\FuncCall && $callable->isFirstClassCallable() && $callable->name instanceof Expr) {
            return $this->isKnown($callable->name);
        }
        if ($this->isObjectProperty($callable)) {
            return true;
        }

        return match (CallableEnum::of($callable)) {
            CallableEnum::Computed => !$this->mayName($callable),
            CallableEnum::ComputedMethod => !$this->reflects,
            default => true,
        };
    }

    /**
     * Tells whether all values of a variable are known.
     *
     * @param string $name Name.
     * @return bool False for one that the unit does not assign.
     */
    private function isVariableKnown(string $name): bool
    {
        if (isset($this->judged[$name])) {
            return true;
        }
        $this->judged[$name] = true;
        $values = $this->values[$name] ?? [null];
        $isKnown = array_filter($values, fn (?Expr $value): bool => $value === null || !$this->isKnown($value)) === [];
        unset($this->judged[$name]);

        return $isKnown;
    }

    /**
     * Tells whether an expression reads a property that holds nothing but objects.
     *
     * @param Expr $value Expression.
     * @return bool True for one of `$this` whose class declares such a type.
     */
    private function isObjectProperty(Expr $value): bool
    {
        $declared = $value instanceof Expr\PropertyFetch && $this->isThis($value->var) && $value->name instanceof Node\Identifier ? $this->source->properties()[$value->name->toString()] ?? [] : [];
        $own = array_filter($declared, fn (MemberData $member): bool => $this->unit->class !== '' && $member->class === $this->unit->class);

        return $own !== [] && array_filter($own, static fn (MemberData $member): bool => !self::isObject($member->type)) === [];
    }

    /**
     * Tells whether a type admits no text and no array, and so nothing that names a function or method.
     *
     * @param Node|null $type Declared type.
     * @return bool True for classes such as `\Closure`, also nullable ones.
     */
    private static function isObject(?Node $type): bool
    {
        $isObject = static fn (Node $part): bool => $part instanceof Node\Name || ($part instanceof Node\Identifier && in_array($part->toLowerString(), ['object', 'null'], true));

        return $type !== null && array_filter(ClassFamily::parts($type), static fn (Node $part): bool => !$isObject($part)) === [];
    }

    /**
     * Tells whether a method is called on an object of the class itself, which is none of reflection.
     *
     * @param Expr\MethodCall|Expr\NullsafeMethodCall|Expr\StaticCall $call Call.
     * @return bool True for `$this` in a class that extends none of these.
     */
    private function isOwn(Expr $call): bool
    {
        $extends = array_filter($this->source->classes()[$this->unit->class] ?? [], static fn (Stmt\ClassLike $declaration): bool => $declaration instanceof Stmt\Class_ && stripos($declaration->extends?->toString() ?? '', 'reflect') !== false);

        return !$call instanceof Expr\StaticCall && $this->isThis($call->var) && $extends === [];
    }

    /**
     * Tells whether an expression is certainly an object of the class whose code this is.
     *
     * @param Expr $value Expression.
     * @return bool True for `$this` outside of closures, which can be bound to others.
     */
    private function isThis(Expr $value): bool
    {
        return $value instanceof Expr\Variable && $value->name === 'this' && !isset($this->rebound[spl_object_id($value)]);
    }

    /**
     * Lists the variables a node uses without letting other code replace their values.
     *
     * @param Node $node Any node.
     * @return list<Expr\Variable> Named variables that it assigns, reads or calls.
     */
    private function harmlessUses(Node $node): array
    {
        $uses = match (true) {
            $node instanceof Expr\Assign, $node instanceof Expr\AssignOp\Coalesce => [$node->var, $node->expr],
            $node instanceof Expr\BinaryOp => [$node->left, $node->right],
            $node instanceof Expr\Ternary => [$node->cond, $node->if, $node->else],
            $node instanceof Expr\BooleanNot, $node instanceof Expr\Instanceof_, $node instanceof Expr\Empty_, $node instanceof Stmt\Return_ => [$node->expr],
            $node instanceof Expr\MethodCall, $node instanceof Expr\NullsafeMethodCall, $node instanceof Expr\PropertyFetch, $node instanceof Expr\NullsafePropertyFetch => [$node->var],
            $node instanceof Expr\Isset_ => $node->vars,
            $node instanceof Stmt\If_, $node instanceof Stmt\ElseIf_ => [$node->cond],
            $node instanceof Node\Param && !$node->byRef, $node instanceof Node\ClosureUse && !$node->byRef => [$node->var],
            $node instanceof Expr\FuncCall && InvocationReader::functionName($node) === 'is_callable' && !$node->isFirstClassCallable() => array_map(static fn (Node\Arg $argument): Expr => $argument->value, array_slice($node->getArgs(), 0, 1)),
            $node instanceof Expr\FuncCall && $node->isFirstClassCallable() => [$node->name],
            default => array_map(static fn (InvocationData $invocation): ?Expr => $invocation->callable, $this->invocations->read($node)),
        };

        return array_values(array_filter($uses, static fn (?Node $use): bool => $use instanceof Expr\Variable && is_string($use->name)));
    }

    /**
     * Tells whether a text may be the name of a function that matters, or of one that calls what it is given.
     *
     * @param Expr $value Expression.
     * @return bool False when its literal parts are in none of these names.
     */
    private function mayName(Expr $value): bool
    {
        return self::matches(self::parts($value), [...$this->revealing, ...CallbackTable::functions()]);
    }

    /**
     * Divides a text into its parts.
     *
     * @param Expr $value Expression.
     * @return list<string|null> Literal parts, and null for everything else.
     */
    private static function parts(Expr $value): array
    {
        return match (true) {
            $value instanceof Node\Scalar\String_ => [$value->value],
            $value instanceof Expr\BinaryOp\Concat => [...self::parts($value->left), ...self::parts($value->right)],
            $value instanceof Node\Scalar\InterpolatedString => array_values(array_map(static fn (Node $part): ?string => $part instanceof Node\InterpolatedStringPart ? $part->value : null, $value->parts)),
            default => [null],
        };
    }

    /**
     * Compares the literal parts of a text with names.
     *
     * @param list<string|null> $parts Parts; null stands for any text.
     * @param list<string> $names Lower-case names.
     * @return bool True when the text may be one of them, also with a leading backslash.
     */
    private static function matches(array $parts, array $names): bool
    {
        $pattern = '~\A' . implode('', array_map(static fn (?string $part): string => $part === null ? '.*' : preg_quote($part, '~'), $parts)) . '\z~is';

        return preg_grep($pattern, [...$names, ...array_map(static fn (string $name): string => "\\{$name}", $names)]) !== [];
    }
}
