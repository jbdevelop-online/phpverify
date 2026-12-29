<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Heap;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;

/**
 * Finds the calls of closures that certainly neither walk nor wrap the object they are given, as `$next($request)` in
 * a function declaring `\Closure $next`.
 *
 * Such a parameter holds no string and no array callable. A closure of array_walk() or array_walk_recursive() rejects
 * a call with one argument, one of mb_convert_variables() too. A closure of exchangeArray() or another method that
 * wraps an object is found where analysed code creates it by name; where analysed code makes a closure of a callable
 * it does not name, no call is certain.
 */
class ClosureCallScanner
{
    /**
     * Finds the harmless calls.
     *
     * @param list<Node> $nodes All name-resolved nodes of the analysed source.
     * @return array<int, true> Function calls by object id; empty when some closure is made of an unresolved callable.
     */
    public function harmlessCalls(array $nodes): array
    {
        $finder = new NodeFinder();
        if ($finder->findFirst($nodes, $this->makesUnresolvedClosure(...)) !== null) {
            return [];
        }
        $calls = [];
        foreach ($finder->findInstanceOf($nodes, Node\FunctionLike::class) as $function) {
            foreach ($function->getParams() as $parameter) {
                $calls += $this->callsOf($parameter, $function);
            }
        }

        return $calls;
    }

    /**
     * Finds the calls with one argument of a parameter that can hold nothing but the closure passed for it.
     *
     * @param Node\Param $parameter Parameter.
     * @param Node\FunctionLike $function Function declaring it.
     * @return array<int, true> Function calls by object id; empty when the parameter has another type or is used in any other way.
     */
    private function callsOf(Node\Param $parameter, Node\FunctionLike $function): array
    {
        $type = $parameter->type instanceof Node\NullableType ? $parameter->type->type : $parameter->type;
        $name = $parameter->var instanceof Expr\Variable ? $parameter->var->name : null;
        if (!$type instanceof Node\Name || $type->toLowerString() !== 'closure' || $parameter->byRef || $parameter->flags !== 0 || !is_string($name)) {
            return [];
        }
        $finder = new NodeFinder();
        $body = $function->getStmts() ?? [];
        $calls = $finder->find($body, static fn (Node $node): bool => $node instanceof Expr\FuncCall && $node->name instanceof Expr\Variable && $node->name->name === $name);
        $uses = $finder->find($body, static fn (Node $node): bool => $node instanceof Expr\Variable && $node->name === $name);
        $hidden = $finder->findFirst($body, static fn (Node $node): bool => match (true) {
            $node instanceof Expr\Variable => !is_string($node->name),
            $node instanceof Expr\FuncCall => $node->name instanceof Node\Name && in_array(strtolower($node->name->getLast()), ['extract', 'parse_str'], true),
            default => $node instanceof Node\FunctionLike || $node instanceof Expr\Eval_ || $node instanceof Expr\Include_,
        });
        if ($hidden !== null || count($uses) !== count($calls)) {
            return [];
        }
        $harmless = array_filter($calls, static fn (Expr\FuncCall $call): bool => !$call->isFirstClassCallable() && count($call->args) === 1 && $call->args[0] instanceof Node\Arg && !$call->args[0]->unpack && $call->args[0]->name === null);

        return array_fill_keys(array_map(spl_object_id(...), $harmless), true);
    }

    /**
     * Tells whether a node makes a closure of a callable that the source does not name.
     *
     * @param Node $node Any node.
     * @return bool True for `$callable(...)`, `$object->$method(...)`, `\Closure::fromCallable($callable)`, a string naming that method and `getClosure()` of a reflection; literal names, closures and named methods are found by the scanners of what they denote.
     */
    private function makesUnresolvedClosure(Node $node): bool
    {
        if ($node instanceof Expr\StaticCall) {
            $argument = $node->isFirstClassCallable() ? null : $node->getArgs()[0] ?? null;

            return (!$node->class instanceof Node\Name || $node->class->toLowerString() === 'closure')
                && (!$node->name instanceof Node\Identifier || $node->name->toLowerString() === 'fromcallable')
                && ($argument === null || $argument->unpack || $this->isUnresolved($argument->value));
        }

        if ($node instanceof Node\Scalar\String_ || $node instanceof Node\InterpolatedStringPart) {
            return stripos($node->value, 'fromcallable') !== false;
        }
        if ($node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall) {
            return $node->isFirstClassCallable() ? !$node->name instanceof Node\Identifier : $node->name instanceof Node\Identifier && $node->name->toLowerString() === 'getclosure';
        }

        return $node instanceof Expr\FuncCall && $node->isFirstClassCallable() && !$node->name instanceof Node\Name && $this->isUnresolved($node->name);
    }

    /**
     * Tells whether a callable is one the source does not name.
     *
     * @param Expr $callable Callable expression.
     * @return bool False for literal strings, closures and arrays with a literal method name.
     */
    private function isUnresolved(Expr $callable): bool
    {
        return in_array(CallableEnum::of($callable), [CallableEnum::Computed, CallableEnum::ComputedMethod], true);
    }
}
