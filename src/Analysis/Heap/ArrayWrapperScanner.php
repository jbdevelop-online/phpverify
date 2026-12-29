<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Heap;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PHPVerify\Analysis\Data\InvocationData;

/**
 * Finds code that may put an object into an ArrayObject or ArrayIterator, whose elements then are the properties of the
 * object: any code can read, write and unset them, private ones included.
 *
 * The scan is syntactic and conservative: only arguments that are certainly arrays are known not to be objects, and a
 * class or method whose name is computed may be a wrapper or refill one with anything but literals, whether the code
 * calls it or gives it to a function of PHP that does. An alias of a class the source does not name may be a wrapper.
 */
class ArrayWrapperScanner
{
    private const array WRAPPERS = ['arrayobject', 'arrayiterator', 'recursivearrayiterator'];

    /** Methods replacing what an existing wrapper holds, or calling a closure that may be one of them. */
    private const array REPLACING_METHODS = ['exchangearray', '__construct', '__unserialize', '__invoke'];

    /**
     * @param InvocationReader $invocations Reader of the callables a node makes PHP call.
     */
    public function __construct(private readonly InvocationReader $invocations = new InvocationReader()) {}

    /**
     * Tells whether code may give any code access to all properties of an object.
     *
     * @param list<Node> $nodes Name-resolved statements or expressions to inspect, including their descendants.
     * @return bool True when some node may wrap an object, extends a wrapper or names one.
     */
    public function wrapsObjects(array $nodes): bool
    {
        return $this->findWraps($nodes) !== [];
    }

    /**
     * Finds every node for which wrapsObjects() holds.
     *
     * @param list<Node> $nodes Name-resolved statements or expressions to inspect, including their descendants.
     * @return list<Node> Nodes that may wrap an object, in source order.
     */
    public function findWraps(array $nodes): array
    {
        $arrays = $this->arrayProperties($nodes);

        return array_values((new NodeFinder())->find($nodes, fn (Node $node): bool => $this->wraps($node, $arrays)));
    }

    /**
     * Tells whether one node may wrap an object.
     *
     * @param Node $node Any node.
     * @param array<int, true> $arrays Property fetches that yield arrays, by object id.
     * @return bool True for a wrapper created or refilled with a possible object, also where the class or method is computed, a subclass of one and a name of one.
     */
    private function wraps(Node $node, array $arrays): bool
    {
        return $this->callsComputedMethod($node) || match (true) {
            $node instanceof Expr\New_ && $node->class instanceof Expr => $this->mayPassObjects($node->getArgs()),
            $node instanceof Expr\New_ => $this->isWrapper($node->class) && ($this->wrapsElements($node->class) || $this->mayPassObject($node, $arrays)),
            ($node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall) && !$node->name instanceof Node\Identifier => !$this->isThis($node->var)
                && ($node->isFirstClassCallable() || $this->mayPassObjects($node->getArgs())),
            $node instanceof Expr\MethodCall, $node instanceof Expr\NullsafeMethodCall => in_array($node->name->toLowerString(), self::REPLACING_METHODS, true)
                && ($node->isFirstClassCallable() || $node->name->toLowerString() === '__unserialize' || $this->mayPassObject($node, $arrays)),
            $node instanceof Expr\FuncCall => InvocationReader::functionName($node) === 'class_alias' && ($node->isFirstClassCallable() || $this->hidesClass($node->getArgs())),
            $node instanceof Stmt\Class_ => $this->isWrapper($node->extends),
            $node instanceof Expr\ClassConstFetch => $this->isWrapper($node->class) && !($node->name instanceof Node\Identifier && $node->name->toLowerString() !== 'class'),
            $node instanceof Node\Scalar\String_ => in_array(strtolower(ltrim($node->value, '\\')), [...self::WRAPPERS, ...self::REPLACING_METHODS, 'class_alias'], true),
            default => false,
        };
    }

    /**
     * Tells whether a class reference names a class whose elements may be the properties of an object.
     *
     * @param Node|null $class Class name, expression or declaration.
     * @return bool True for ArrayObject, ArrayIterator and RecursiveArrayIterator.
     */
    private function isWrapper(?Node $class): bool
    {
        return $class instanceof Node\Name && in_array($class->toLowerString(), self::WRAPPERS, true);
    }

    /**
     * Tells whether a wrapper wraps the objects among its elements too, as getChildren() does.
     *
     * @param Node $class Name of a wrapper.
     * @return bool True for RecursiveArrayIterator.
     */
    private function wrapsElements(Node $class): bool
    {
        return $class instanceof Node\Name && $class->toLowerString() === 'recursivearrayiterator';
    }

    /**
     * Tells whether the first argument of a call may be an object.
     *
     * @param Expr\CallLike $call Call that is no first-class callable.
     * @param array<int, true> $arrays Property fetches that yield arrays, by object id.
     * @return bool False without arguments and where the wrapped value is certainly an array.
     */
    private function mayPassObject(Expr\CallLike $call, array $arrays): bool
    {
        $argument = $call->getArgs()[0] ?? null;
        $value = $argument?->value;

        return $argument !== null && ($argument->unpack || !($value instanceof Expr\Array_ || $value instanceof Expr\Cast\Array_ || isset($arrays[spl_object_id($value)])));
    }

    /**
     * Tells whether a node makes PHP call a method whose name is computed with a possible object, or makes a closure of one.
     *
     * @param Node $node Any node.
     * @return bool False for methods of `$this`.
     */
    private function callsComputedMethod(Node $node): bool
    {
        if ($node instanceof Expr\CallLike && ($node->isFirstClassCallable() || $node instanceof Expr\StaticCall)) {
            return $this->isComputedMethod($node);
        }

        return array_filter($this->invocations->read($node), fn (InvocationData $invocation): bool => $invocation->callable !== null && $this->isComputedMethod($invocation->callable) && $invocation->mayPassObject()) !== [];
    }

    /**
     * Tells whether class_alias() may give another name to a class that this scan or that of callables looks for by its own.
     *
     * @param array<Node\Arg> $arguments Arguments of class_alias().
     * @return bool False where the first one names any other class.
     */
    private function hidesClass(array $arguments): bool
    {
        $class = $arguments[0] ?? null;
        $name = match (true) {
            $class === null, $class->unpack, $class->name !== null => null,
            $class->value instanceof Node\Scalar\String_ => strtolower(ltrim($class->value->value, '\\')),
            $class->value instanceof Expr\ClassConstFetch && $class->value->class instanceof Node\Name && $class->value->name instanceof Node\Identifier && $class->value->name->toLowerString() === 'class' => $class->value->class->toLowerString(),
            default => null,
        };

        return $name === null || $name === 'closure' || in_array($name, self::WRAPPERS, true) || CallbackTable::ofClass($name) !== null;
    }

    /**
     * Tells whether an expression used as a callable is a method whose name is computed.
     *
     * @param Expr $callable Called expression.
     * @return bool False for a literal method name, for methods of `$this` and for other expressions.
     */
    private function isComputedMethod(Expr $callable): bool
    {
        $called = $callable instanceof Expr\FuncCall && $callable->isFirstClassCallable() ? $callable->name : $callable;

        return CallableEnum::of($callable) === CallableEnum::ComputedMethod && !match (true) {
            $called instanceof Expr\Array_ => $this->isOwnMethod($called),
            $called instanceof Expr\MethodCall => $this->isThis($called->var),
            default => false,
        };
    }

    /**
     * Tells whether an array callable is certainly a method of `$this`.
     *
     * @param Expr\Array_ $callable Array callable.
     * @return bool True for `[$this, $method]`.
     */
    private function isOwnMethod(Expr\Array_ $callable): bool
    {
        [$object, $method] = [$callable->items[0] ?? null, $callable->items[1] ?? null];

        return count($callable->items) === 2 && $object !== null && $method !== null && !$object->unpack && !$method->unpack && $object->key === null && $method->key === null && $this->isThis($object->value);
    }

    /**
     * Tells whether an expression is `$this`, whose class is analysed and found on its own when it extends a wrapper.
     *
     * @param Node $node Expression.
     * @return bool True for the variable `$this`.
     */
    private function isThis(Node $node): bool
    {
        return $node instanceof Expr\Variable && $node->name === 'this';
    }

    /**
     * Tells whether some argument may be or hold an object.
     *
     * @param array<Node\Arg> $arguments Arguments of a call.
     * @return bool False where every argument is a literal.
     */
    private function mayPassObjects(array $arguments): bool
    {
        return array_filter($arguments, static fn (Node\Arg $argument): bool => $argument->unpack || !LiteralValue::matches($argument->value)) !== [];
    }

    /**
     * Finds the reads of `$this->property` where every surrounding class declares the property as an array.
     *
     * @param list<Node> $nodes Nodes containing the classes.
     * @return array<int, true> Property fetches by object id.
     */
    private function arrayProperties(array $nodes): array
    {
        $finder = new NodeFinder();
        $arrays = [];
        $others = [];
        foreach ($finder->findInstanceOf($nodes, Stmt\ClassLike::class) as $class) {
            $declared = $this->declaredArrays($class);
            foreach ($finder->findInstanceOf($class->stmts, Expr\PropertyFetch::class) as $fetch) {
                $own = $fetch->var instanceof Expr\Variable && $fetch->var->name === 'this' && $fetch->name instanceof Node\Identifier;
                if ($own && in_array($fetch->name->toString(), $declared, true)) {
                    $arrays[spl_object_id($fetch)] = true;
                } else {
                    $others[spl_object_id($fetch)] = true;
                }
            }
        }

        return array_diff_key($arrays, $others);
    }

    /**
     * Lists the properties a class declares with the type array, which can never hold an object.
     *
     * @param Stmt\ClassLike $class Class, trait, interface or enum.
     * @return list<string> Property names, promoted ones included.
     */
    private function declaredArrays(Stmt\ClassLike $class): array
    {
        $isArray = static fn (?Node $type): bool => $type instanceof Node\Identifier && $type->toLowerString() === 'array';
        $names = [];
        foreach ($class->getProperties() as $property) {
            if ($isArray($property->type)) {
                array_push($names, ...array_map(static fn (Node\PropertyItem $item): string => $item->name->toString(), $property->props));
            }
        }
        foreach ($class->getMethod('__construct')?->params ?? [] as $parameter) {
            if ($parameter->flags !== 0 && $isArray($parameter->type) && $parameter->var instanceof Expr\Variable && is_string($parameter->var->name)) {
                $names[] = $parameter->var->name;
            }
        }

        return $names;
    }
}
