<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Escape;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PHPVerify\Analysis\Escape\Data\MemberData;

/**
 * Tells which declared method a call runs, from the class its receiver certainly has.
 *
 * A receiver is known when it is `$this`, a new object, a property whose type names one class, or a parameter of such a
 * type that keeps its value. The method is then the one this class declares or inherits, or one that a subclass puts in
 * its place. Nothing is told about a class whose declaration is not certain or that may have the method from elsewhere.
 */
final readonly class MethodResolver
{
    /**
     * @param SourceCode $source Analysed source.
     */
    public function __construct(private SourceCode $source) {}

    /**
     * Finds the calls of a file that run a method the source declares, whatever object of the source receives them.
     *
     * @param list<Node> $nodes Name-resolved nodes of the file.
     * @return array<int, true> Calls by object id.
     */
    public function declaredCalls(array $nodes): array
    {
        $calls = [];
        $this->collect($nodes, '', null, $calls);

        return $calls;
    }

    /**
     * Finds the class known to receive a call, if it certainly provides the method.
     *
     * @param Expr\MethodCall|Expr\NullsafeMethodCall|Expr\StaticCall|Expr\New_ $call Call.
     * @param string $class Lower-case name of the class-like whose code contains it.
     * @param Node\FunctionLike|null $function Innermost function containing it.
     * @return string|null Lower-case name of a class of the source, or null when the call may run another method.
     */
    public function receiver(Expr\MethodCall|Expr\NullsafeMethodCall|Expr\StaticCall|Expr\New_ $call, string $class, ?Node\FunctionLike $function): ?string
    {
        $method = match (true) {
            $call instanceof Expr\New_ => '__construct',
            $call->name instanceof Node\Identifier => $call->name->toLowerString(),
            default => null,
        };
        $receiver = $call instanceof Expr\StaticCall || $call instanceof Expr\New_ ? $call->class : $call->var;
        $known = $method === null ? null : ($receiver instanceof Node\Name ? $this->named($receiver, $class) : ($receiver instanceof Expr ? $this->classOf($receiver, $class, $function) : null));

        return $known !== null && $method !== null && $this->provider($known, $method) !== null ? $known : null;
    }

    /**
     * Records the calls of declared methods in some nodes.
     *
     * @param array<Node> $nodes Nodes.
     * @param string $class Class-like containing them.
     * @param Node\FunctionLike|null $function Innermost function containing them.
     * @param array<int, true> $calls Calls found.
     */
    private function collect(array $nodes, string $class, ?Node\FunctionLike $function, array &$calls): void
    {
        foreach ($nodes as $node) {
            if (($node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall || $node instanceof Expr\StaticCall) && $this->receiver($node, $class, $function) !== null) {
                $calls[spl_object_id($node)] = true;
            }
            foreach ($node->getSubNodeNames() as $name) {
                $children = array_filter(is_array($node->{$name}) ? $node->{$name} : [$node->{$name}], static fn (mixed $child): bool => $child instanceof Node);
                $this->collect($children, $node instanceof Stmt\ClassLike ? SourceCode::key($node) : $class, $node instanceof Node\FunctionLike ? $node : $function, $calls);
            }
        }
    }

    /**
     * Finds the class an expression has an object of.
     *
     * @param Expr $value Receiver of a call.
     * @param string $class Class-like containing it.
     * @param Node\FunctionLike|null $function Innermost function containing it.
     * @return string|null Lower-case name, or null when it is not certain.
     */
    private function classOf(Expr $value, string $class, ?Node\FunctionLike $function): ?string
    {
        return match (true) {
            $value instanceof Expr\Variable && $value->name === 'this' => $function instanceof Stmt\ClassMethod && $class !== '' ? $class : null,
            $value instanceof Expr\Variable && is_string($value->name) => $this->ofParameter($value->name, $class, $function),
            $value instanceof Expr\New_ => $value->class instanceof Node\Name ? $this->named($value->class, $class) : null,
            $value instanceof Expr\PropertyFetch && $value->name instanceof Node\Identifier && $value->var instanceof Expr\Variable && $value->var->name === 'this' && $function instanceof Stmt\ClassMethod => $this->ofProperty($value->name->toString(), $class),
            default => null,
        };
    }

    /**
     * Finds the class of a parameter that only receives calls and accesses, so that nothing replaces its value.
     *
     * @param string $name Name.
     * @param string $class Class-like containing the function.
     * @param Node\FunctionLike|null $function Function.
     * @return string|null Lower-case name, or null.
     */
    private function ofParameter(string $name, string $class, ?Node\FunctionLike $function): ?string
    {
        $finder = new NodeFinder();
        foreach ($function?->getParams() ?? [] as $parameter) {
            if ($parameter->var instanceof Expr\Variable && $parameter->var->name === $name && !$parameter->byRef && !$parameter->variadic) {
                $body = $function?->getStmts() ?? [];
                $receiving = [];
                foreach ($finder->findInstanceOf($body, Expr::class) as $node) {
                    $receiver = $node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall || $node instanceof Expr\PropertyFetch || $node instanceof Expr\NullsafePropertyFetch ? $node->var : null;
                    $receiving += $receiver instanceof Expr\Variable ? [spl_object_id($receiver) => true] : [];
                }
                $replaced = $finder->findFirst($body, static fn (Node $node): bool => $node instanceof Expr\Include_ || $node instanceof Expr\Eval_
                    || ($node instanceof Expr\FuncCall && in_array($node->name instanceof Node\Name ? strtolower($node->name->getLast()) : '', ['extract', 'parse_str', ''], true))
                    || ($node instanceof Expr\Variable && (!is_string($node->name) || ($node->name === $name && !isset($receiving[spl_object_id($node)])))));

                return $replaced === null ? $this->ofType($parameter->type, $class) : null;
            }
        }

        return null;
    }

    /**
     * Finds the class a property of `$this` has an object of, where the class itself declares the property.
     *
     * @param string $name Name.
     * @param string $class Class-like whose code reads it.
     * @return string|null Lower-case name, or null.
     */
    private function ofProperty(string $name, string $class): ?string
    {
        $declared = array_values(array_filter($this->source->properties()[$name] ?? [], static fn (MemberData $property): bool => $property->class === $class));

        return count($declared) === 1 ? $this->ofType($declared[0]->type, $class) : null;
    }

    /**
     * Finds the only class a declared type admits objects of.
     *
     * @param Node|null $type Declared type.
     * @param string $class Class-like containing it.
     * @return string|null Lower-case name, or null for every other type.
     */
    private function ofType(?Node $type, string $class): ?string
    {
        $type = $type instanceof Node\NullableType ? $type->type : $type;

        return $type instanceof Node\Name ? $this->named($type, $class) : null;
    }

    /**
     * Resolves the name of a class.
     *
     * @param Node\Name $name Name in code.
     * @param string $class Class-like containing it.
     * @return string|null Lower-case name, or null when there is no such class.
     */
    private function named(Node\Name $name, string $class): ?string
    {
        return match ($name->toLowerString()) {
            'self', 'static' => $class === '' ? null : $class,
            'parent' => $this->parent($class),
            default => $name->toLowerString(),
        };
    }

    /**
     * Returns the parent of a class.
     *
     * @param string $class Lower-case name.
     * @return string|null Lower-case name, or null when it has none or is not declared exactly once.
     */
    private function parent(string $class): ?string
    {
        $declarations = $this->source->classes()[$class] ?? [];

        return count($declarations) === 1 && $declarations[0] instanceof Stmt\Class_ ? $declarations[0]->extends?->toLowerString() : null;
    }

    /**
     * Finds the class-like whose code runs when an object of exactly this class receives a call.
     *
     * @param string $class Lower-case name of the class, or of a trait for the object using it.
     * @param string $method Lower-case name of the method.
     * @return string|null Lower-case name of the class or trait declaring it, or null when that is not certain.
     */
    private function provider(string $class, string $method): ?string
    {
        for ($seen = [], $current = $class; $current !== null && !isset($seen[$current]); $current = $this->parent($current)) {
            $seen[$current] = true;
            $declarations = $this->source->classes()[$current] ?? [];
            if (count($declarations) !== 1 || $declarations[0] instanceof Stmt\Interface_) {
                return null;
            }
            $own = array_values(array_filter($this->source->methods()[$method] ?? [], static fn (MemberData $member): bool => $member->class === $current && $member->hasUnit));
            if ($own !== []) {
                return $own[0]->isAbstract ? null : $current;
            }
            foreach ($declarations[0]->getTraitUses() as $use) {
                if ($use->adaptations !== []) {
                    return null;
                }
                foreach ($use->traits as $trait) {
                    if (count($this->source->classes()[$trait->toLowerString()] ?? []) !== 1) {
                        return null;
                    }
                    $provider = $this->provider($trait->toLowerString(), $method);
                    if ($provider !== null) {
                        return $provider;
                    }
                }
            }
        }

        return null;
    }
}
