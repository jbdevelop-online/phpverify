<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Heap;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;
use PHPVerify\Analysis\Data\InvocationData;

/**
 * Finds code that may use reflection to write private properties, to create objects without their constructor or to
 * call what the source does not name.
 *
 * Methods with names that other classes have too, as `setValue()` and `invoke()`, count only where the source mentions
 * reflection or creates an object of a class it does not name.
 */
final class ReflectionScanner
{
    /** Methods that only reflection has. */
    private const array OWN_METHODS = [
        'setrawvalue', 'setrawvaluewithoutlazyinitialization', 'newinstancewithoutconstructor',
        'newlazyghost', 'newlazyproxy', 'resetaslazyghost', 'resetaslazyproxy',
    ];

    /** Those of them that create an object, or initialize one again. */
    private const array CREATING_METHODS = ['newinstancewithoutconstructor', 'newlazyghost', 'newlazyproxy', 'resetaslazyghost', 'resetaslazyproxy'];

    /** Methods writing a property of their first argument, or calling something with their arguments. */
    private const array COMMON_METHODS = ['setvalue', 'invoke', 'invokeargs', 'newinstance', 'newinstanceargs'];

    /**
     * @param InvocationReader $invocations Reader of the callables a node makes PHP call.
     */
    public function __construct(private readonly InvocationReader $invocations = new InvocationReader()) {}

    /**
     * Finds such code in a whole source.
     *
     * @param list<Node> $nodes All name-resolved nodes of the analysed source.
     * @return list<Node> Nodes in source order.
     */
    public function findReflections(array $nodes): array
    {
        $finder = new NodeFinder();
        $mentioned = $finder->findFirst($nodes, $this->mayProvideReflection(...)) !== null;

        return array_values($finder->find($nodes, fn (Node $node): bool => $this->reflects($node, $mentioned) || ($mentioned && $this->callsComputed($node))));
    }

    /**
     * Finds code that creates objects of any class without running their constructor.
     *
     * @param list<Node> $nodes All name-resolved nodes of the analysed source.
     * @return list<Node> Calls and strings naming a method that does.
     */
    public function findCreations(array $nodes): array
    {
        return array_values((new NodeFinder())->find($nodes, static fn (Node $node): bool => in_array(strtolower(match (true) {
            $node instanceof Node\Scalar\String_ => $node->value,
            ($node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall) && $node->name instanceof Node\Identifier => $node->name->toString(),
            default => '',
        }), self::CREATING_METHODS, true)));
    }

    /**
     * Tells whether code may write an object through reflection it is given.
     *
     * @param list<Node> $nodes Statements or expressions to inspect, including their descendants.
     * @return bool True when some node calls or names a method that reflection has.
     */
    public function mayReflect(array $nodes): bool
    {
        return (new NodeFinder())->findFirst($nodes, fn (Node $node): bool => $this->reflects($node, true)) !== null;
    }

    /**
     * Tells whether a node mentions reflection or may create an object of any class.
     *
     * @param Node $node Any node.
     * @return bool True for a class, method or string whose name contains `reflect` and for `new $class`.
     */
    private function mayProvideReflection(Node $node): bool
    {
        $name = match (true) {
            $node instanceof Node\Name, $node instanceof Node\Identifier => $node->toString(),
            $node instanceof Node\Scalar\String_, $node instanceof Node\InterpolatedStringPart => $node->value,
            default => '',
        };

        return stripos($name, 'reflect') !== false || ($node instanceof Expr\New_ && $node->class instanceof Expr);
    }

    /**
     * Tells whether a node uses a method of reflection that may change or create an object, or names one in a string.
     *
     * @param Node $node Any node.
     * @param bool $common Whether methods count that other classes have too.
     * @return bool False where the arguments are literals, unless the method needs none.
     */
    private function reflects(Node $node, bool $common): bool
    {
        $methods = $common ? [...self::OWN_METHODS, ...self::COMMON_METHODS] : self::OWN_METHODS;
        if ($node instanceof Node\Scalar\String_) {
            return in_array(strtolower($node->value), $methods, true);
        }
        if (!($node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall) || !$node->name instanceof Node\Identifier) {
            return false;
        }
        $method = $node->name->toLowerString();
        if (!in_array($method, $methods, true) || in_array($method, self::OWN_METHODS, true) || $node->isFirstClassCallable()) {
            return in_array($method, $methods, true);
        }
        $arguments = $node->getArgs();
        $considered = $method === 'setvalue' ? array_slice($arguments, 0, 1) : $arguments;
        $mayPassObject = array_filter($considered, static fn (Node\Arg $argument): bool => $argument->unpack || $argument->name !== null || !LiteralValue::matches($argument->value)) !== [];

        return $mayPassObject && ($method !== 'setvalue' || count($arguments) > 1 || $arguments[0]->unpack);
    }

    /**
     * Tells whether a node calls something the source does not name, which needs no object to be a method of reflection
     * creating one.
     *
     * @param Node $node Any node.
     * @return bool False for methods of `$this` and for callables the source names.
     */
    private function callsComputed(Node $node): bool
    {
        if ($node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall) {
            return !$node->name instanceof Node\Identifier && !($node->var instanceof Expr\Variable && $node->var->name === 'this');
        }

        return array_filter($this->invocations->read($node), static fn (InvocationData $invocation): bool => in_array($invocation->kind(), [CallableEnum::Computed, CallableEnum::ComputedMethod], true)) !== [];
    }
}
