<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Heap;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PHPVerify\Analysis\Data\InvocationData;
use PHPVerify\Analysis\Heap\Data\SourceFactsData;

/**
 * Finds the calls of variables that certainly neither walk nor wrap an object they are given, as `$next($request)` in
 * a function declaring `\Closure $next` and `usort($items, $compare)` after `$compare = fn ($a, $b) => ...`.
 *
 * A variable counts when the function only assigns, compares and calls it, so that nothing else can replace its value.
 * One that is assigned named callables and closures written in place calls nothing the scanners of those do not find. A
 * parameter declared `\Closure` holds no string and no array callable. A closure of array_walk() or
 * array_walk_recursive() rejects a call with one argument, one of mb_convert_variables() too. A closure of
 * exchangeArray() or another method that wraps an object is found where analysed code creates it by name; where
 * analysed code makes a closure of a callable it does not name, no call of a parameter is certain.
 */
final class CallableVariableScanner
{
    /**
     * @param InvocationReader $invocations Reader of the callables a node makes PHP call.
     */
    public function __construct(private readonly InvocationReader $invocations = new InvocationReader()) {}

    /**
     * Finds the harmless calls.
     *
     * @param list<Node> $nodes Name-resolved nodes of a file of the analysed source.
     * @param SourceFactsData $facts What is known about the whole source.
     * @return array<int, true> Nodes calling only such variables, or making PHP call them, by object id.
     */
    public function harmlessCalls(array $nodes, SourceFactsData $facts): array
    {
        if ($facts->declaresCallingFunction) {
            return [];
        }
        $harmless = [];
        foreach ((new NodeFinder())->findInstanceOf($nodes, Node\FunctionLike::class) as $function) {
            $harmless += $function instanceof Expr\ArrowFunction && $function->params === [] ? [] : $this->callsIn($function, !$facts->makesUnresolvedClosures);
        }

        return $harmless;
    }

    /**
     * Tells whether a node declares a function named like one of PHP that calls a callable.
     *
     * @param Node $node Any node.
     * @return bool True for such a function in any namespace.
     */
    public function declaresCallingFunction(Node $node): bool
    {
        return $node instanceof Stmt\Function_ && CallbackTable::ofFunction($node->name->toString()) !== null;
    }

    /**
     * Finds the harmless calls in one function.
     *
     * @param Node\FunctionLike $function Function, method or closure.
     * @param bool $trustsClosures Whether a call of a closure passed to the function with one argument is harmless.
     * @return array<int, true> Calls by object id.
     */
    private function callsIn(Node\FunctionLike $function, bool $trustsClosures): array
    {
        $finder = new NodeFinder();
        $body = $function->getStmts() ?? [];
        $parameters = $this->parameters($function);
        if ($body === [] || $finder->findFirst($body, $this->hidesVariables(...)) !== null) {
            return [];
        }
        $uses = [];
        foreach ($finder->findInstanceOf($body, Expr\Variable::class) as $variable) {
            $uses[$variable->name][spl_object_id($variable)] = true;
        }
        $calls = [];
        $assigned = [];
        foreach ($finder->findInstanceOf($body, Node::class) as $node) {
            foreach ($this->plainUses($node) as $variable) {
                unset($uses[$variable->name][spl_object_id($variable)]);
            }
            if ($node instanceof Expr\Assign && $node->var instanceof Expr\Variable) {
                $assigned[$node->var->name] = ($assigned[$node->var->name] ?? true) && !$this->isUnresolved($node->expr);
            }
            $computed = array_filter($this->invocations->read($node), static fn (InvocationData $invocation): bool => $invocation->kind() === CallableEnum::Computed);
            if ($computed !== []) {
                $calls[] = [$node, $computed];
            }
        }
        $isHarmless = static function (InvocationData $invocation) use ($uses, $assigned, $parameters, $function, $trustsClosures): bool {
            $name = $invocation->callable instanceof Expr\Variable ? $invocation->callable->name : null;
            if ($name === null || ($uses[$name] ?? []) !== [] || !($assigned[$name] ?? true)) {
                return false;
            }

            return array_key_exists($name, $parameters)
                ? $parameters[$name] && $trustsClosures && $invocation->arguments !== null && count($invocation->arguments) <= 1
                : isset($assigned[$name]) && !$function instanceof Expr\ArrowFunction;
        };
        $harmless = array_filter($calls, static fn (array $call): bool => array_filter($call[1], static fn (InvocationData $invocation): bool => !$isHarmless($invocation)) === []);

        return array_fill_keys(array_map(static fn (array $call): int => spl_object_id($call[0]), $harmless), true);
    }

    /**
     * Lists the variables a function gets its values of from elsewhere.
     *
     * @param Node\FunctionLike $function Function, method or closure.
     * @return array<string, bool> Whether each can hold nothing but a closure the caller passes, by name.
     */
    private function parameters(Node\FunctionLike $function): array
    {
        $parameters = [];
        foreach ($function->getParams() as $parameter) {
            $type = $parameter->type instanceof Node\NullableType ? $parameter->type->type : $parameter->type;
            $parameters[$parameter->var->name] = $type instanceof Node\Name && $type->toLowerString() === 'closure' && !$parameter->byRef && $parameter->flags === 0;
        }
        foreach ($function instanceof Expr\Closure ? $function->uses : [] as $use) {
            $parameters[$use->var->name] = false;
        }

        return $parameters;
    }

    /**
     * Lists the variables a node uses in a way that does not let other code replace their values.
     *
     * @param Node $node Any node.
     * @return list<Expr\Variable> Variables called, compared or assigned.
     */
    private function plainUses(Node $node): array
    {
        $uses = match (true) {
            $node instanceof Expr\Assign => [$node->var],
            $node instanceof Expr\BinaryOp\Identical, $node instanceof Expr\BinaryOp\NotIdentical => [$node->left, $node->right],
            default => array_map(static fn (InvocationData $invocation): ?Expr => $invocation->callable, $this->invocations->read($node)),
        };

        return array_values(array_filter($uses, static fn (?Expr $use): bool => $use instanceof Expr\Variable));
    }

    /**
     * Tells whether a node may assign variables it does not name.
     *
     * @param Node $node Node of a function body.
     * @return bool True for variable variables, extract(), parse_str(), eval, include and require.
     */
    private function hidesVariables(Node $node): bool
    {
        return match (true) {
            $node instanceof Expr\Variable => !is_string($node->name),
            $node instanceof Expr\FuncCall => in_array(InvocationReader::functionName($node), ['extract', 'parse_str'], true),
            default => $node instanceof Expr\Eval_ || $node instanceof Expr\Include_,
        };
    }

    /**
     * Tells whether a node makes a closure of a callable that the source does not name.
     *
     * @param Node $node Any node.
     * @return bool True for `$callable(...)`, `$object->$method(...)`, `\Closure::fromCallable($callable)`, a string naming that method and `getClosure()` of a reflection; closures of named callables are found by the scanners of what they denote.
     */
    public function makesUnresolvedClosure(Node $node): bool
    {
        return match (true) {
            $node instanceof Node\Scalar\String_, $node instanceof Node\InterpolatedStringPart => stripos($node->value, 'fromcallable') !== false,
            $node instanceof Expr\CallLike && $node->isFirstClassCallable() => $this->isUnresolved($node),
            $node instanceof Expr\StaticCall => (!$node->class instanceof Node\Name || $node->class->toLowerString() === 'closure')
                && (!$node->name instanceof Node\Identifier || $node->name->toLowerString() === 'fromcallable') && $this->isUnresolved($node),
            $node instanceof Expr\MethodCall, $node instanceof Expr\NullsafeMethodCall => $node->name instanceof Node\Identifier && $node->name->toLowerString() === 'getclosure',
            default => false,
        };
    }

    /**
     * Tells whether a callable called with one argument is one the source does not name.
     *
     * @param Expr $callable Callable expression.
     * @return bool False for named functions and methods and for closures written in place.
     */
    private function isUnresolved(Expr $callable): bool
    {
        return in_array(CallableEnum::of($callable, 1), [CallableEnum::Computed, CallableEnum::ComputedMethod], true);
    }
}
