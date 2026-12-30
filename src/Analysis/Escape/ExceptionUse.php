<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Escape;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Escape\Data\MemberData;

/**
 * What code does with exceptions that it does with no other object, so that ObjectFlow can follow them.
 *
 * An exception holds the arguments of the calls that ran when it was made, as a property would. Only PHP's own methods
 * and what they return are known to tell nothing about these. Code outside the source that is given an exception, as a
 * logger is, may keep it, whatever it returns, so it lets an exception escape like any other object.
 */
final readonly class ExceptionUse
{
    /** Functions of PHP that return a text, a number or a truth about an object and none of its content. */
    private const array DESCRIBING = [
        'get_class', 'get_parent_class', 'get_debug_type', 'gettype', 'is_a', 'is_subclass_of', 'is_object', 'is_array', 'is_string', 'is_null', 'is_scalar', 'is_callable',
        'method_exists', 'property_exists', 'class_implements', 'class_parents', 'class_uses', 'spl_object_id', 'spl_object_hash', 'strval', 'sprintf', 'printf', 'error_log', 'print_r', 'var_dump', 'var_export', 'json_encode',
    ];

    /**
     * @param SourceCode $source Analysed source.
     * @param ClassFamily $family Names of the exceptions.
     */
    public function __construct(private SourceCode $source, private ClassFamily $family) {}

    /**
     * Tells whether asking an exception for something the source does not declare gives an exception.
     *
     * @param Expr $access Access to a member of an exception.
     * @return bool True for the method returning the previous one.
     */
    public function yields(Expr $access): bool
    {
        return ($access instanceof Expr\MethodCall || $access instanceof Expr\NullsafeMethodCall || $access instanceof Expr\StaticCall)
            && $access->name instanceof Node\Identifier && $access->name->toLowerString() === 'getprevious';
    }

    /**
     * Tells whether an expression creates an object whose class the code computes, which may be an exception.
     *
     * @param Expr $value Expression.
     * @return bool True for `new $class` and the methods of reflection that create objects.
     */
    public function creates(Expr $value): bool
    {
        return ($value instanceof Expr\New_ && $value->class instanceof Expr)
            || (($value instanceof Expr\MethodCall || $value instanceof Expr\NullsafeMethodCall) && $value->name instanceof Node\Identifier && in_array($value->name->toLowerString(), ['newinstance', 'newinstanceargs', 'newinstancewithoutconstructor'], true));
    }

    /**
     * Tells whether the place of an exception throws it, or gives it to code of PHP that keeps it at most as the previous one.
     *
     * @param Expr $value Exception.
     * @param list<Node> $parents Nodes it is in, the closest first.
     * @param string $class Class-like whose code this is.
     * @return bool False when another rule has to tell.
     */
    public function isKept(Expr $value, array $parents, string $class): bool
    {
        [$parent, $call] = [...$parents, null, null];
        if ($parent instanceof Expr\Throw_ || ($parent instanceof Stmt\Return_ && $this->isExcluded($parents, $class))) {
            return true;
        }
        if (!$parent instanceof Node\Arg || $parent->unpack || !$call instanceof Expr\CallLike) {
            return false;
        }

        return $call instanceof Expr\FuncCall ? in_array($this->undeclared($call), self::DESCRIBING, true) : $this->isPrevious($parent, $call, $class);
    }

    /**
     * Tells whether PHP gives exceptions nobody caught to a function that does not declare what it is given.
     *
     * @param Node $node Any node.
     * @param string $class Class-like whose code this is.
     * @return bool True for a call of set_exception_handler() unless every function it may name declares the type of its parameter.
     */
    public function isHandledUntyped(Node $node, string $class): bool
    {
        if (!$node instanceof Expr\FuncCall || !$node->name instanceof Node\Name || strtolower($node->name->getLast()) !== 'set_exception_handler' || $node->isFirstClassCallable()) {
            return false;
        }
        $handler = ($node->getArgs()[0] ?? null)?->value;
        if ($handler instanceof Expr\ConstFetch && $handler->name->toLowerString() === 'null') {
            return false;
        }
        if ($handler instanceof Expr\Closure || $handler instanceof Expr\ArrowFunction) {
            return !$this->isDeclared($handler->params[0] ?? null, $class);
        }
        $name = match (true) {
            $handler instanceof Expr\Array_ => ($handler->items[1] ?? null)?->value,
            $handler instanceof Expr\CallLike && $handler->isFirstClassCallable() && property_exists($handler, 'name') => $handler->name,
            default => $handler,
        };
        $text = match (true) {
            $name instanceof Node\Scalar\String_ => $name->value,
            $name instanceof Node\Identifier, $name instanceof Node\Name => $name->toString(),
            default => '',
        };
        $member = strtolower(substr((string) strrchr(':' . strtr($text, '\\', ':'), ':'), 1));
        $functions = array_merge(...array_values(array_filter($this->source->functions(), static fn (string|int $function): bool => substr((string) strrchr("\\{$function}", '\\'), 1) === $member, ARRAY_FILTER_USE_KEY)));
        $called = [...$this->source->methods()[$member] ?? [], ...$functions];

        return $called === [] || array_filter($called, fn (MemberData $function): bool => !$this->isDeclared($function->parameters[0] ?? null, $function->class)) !== [];
    }

    /**
     * Tells whether a parameter declares that it is given an exception.
     *
     * @param Node\Param|null $parameter First parameter, or null when there is none to receive it.
     * @param string $class Class-like containing it.
     * @return bool True without a parameter too.
     */
    private function isDeclared(?Node\Param $parameter, string $class): bool
    {
        return $parameter === null || (!$parameter->variadic && $this->family->isKeptBy($parameter->type, $class));
    }

    /**
     * Tells whether an argument becomes the previous exception of one that PHP declares.
     *
     * @param Node\Arg $argument Argument.
     * @param Expr\CallLike $call Call.
     * @param string $class Class-like whose code this is.
     * @return bool True when the constructor, also called as that of the parent, declares an exception for it.
     */
    private function isPrevious(Node\Arg $argument, Expr\CallLike $call, string $class): bool
    {
        $isConstructor = $call instanceof Expr\New_ || ($call instanceof Expr\StaticCall && $call->name instanceof Node\Identifier && $call->name->toLowerString() === '__construct');
        $name = $isConstructor && $call->class instanceof Node\Name ? $this->constructing($this->resolved($call->class, $class)) : null;
        if ($name === null || !class_exists($name, false) || !(new \ReflectionClass($name))->isInternal() || !is_subclass_of($name, \Throwable::class, true)) {
            return false;
        }
        $isPositional = array_filter($call->getArgs(), static fn (Node\Arg $other): bool => $other->unpack) === [];
        $position = $argument->name?->toString() ?? array_search($argument, $call->getArgs(), true);

        return $isPositional && array_filter((new \ReflectionMethod($name, '__construct'))->getParameters(), static fn (\ReflectionParameter $parameter): bool => in_array($position, [$parameter->getPosition(), $parameter->getName()], true)
            && ltrim((string) $parameter->getType(), '?') === \Throwable::class) !== [];
    }

    /**
     * Names the function that a call invokes when the source declares none it may invoke.
     *
     * @param Expr\FuncCall $call Call.
     * @return string|null Lower-case name, for an unqualified one that of the global function; null for a computed name and a function of the source.
     */
    private function undeclared(Expr\FuncCall $call): ?string
    {
        if (!$call->name instanceof Node\Name) {
            return null;
        }
        $names = [$call->name->toLowerString(), ($call->name->getAttribute('namespacedName') ?? $call->name)->toLowerString()];

        return array_intersect_key(array_fill_keys($names, true), $this->source->functions()) === [] ? $names[0] : null;
    }

    /**
     * Tells whether a function returns no exception, so that an expression it returns is none.
     *
     * @param list<Node> $parents Nodes the expression is in.
     * @param string $class Class-like whose code this is.
     * @return bool True when every type it declares is a scalar, or a class of the source or of PHP that no exception is.
     */
    private function isExcluded(array $parents, string $class): bool
    {
        $function = current(array_filter($parents, static fn (Node $parent): bool => $parent instanceof Node\FunctionLike));
        $type = $function === false ? null : $function->getReturnType();
        $isUnknown = fn (Node $part): bool => $part instanceof Node\Name && !$part->isSpecialClassName() && !isset($this->source->classes()[$part->toLowerString()])
            && !(class_exists($part->toString(), false) && (new \ReflectionClass($part->toString()))->isInternal());

        return $type !== null && !$this->family->isNamedBy($type, $class) && !ClassFamily::isOpen($type) && array_filter(ClassFamily::parts($type), $isUnknown) === [];
    }

    /**
     * Finds the class outside the source whose constructor a class inherits.
     *
     * @param string|null $name Lower-case class name.
     * @return string|null That class, or null when the source declares the constructor or does not tell.
     */
    private function constructing(?string $name): ?string
    {
        $seen = [];
        while ($name !== null && isset($this->source->classes()[$name])) {
            $declarations = $this->source->classes()[$name];
            $own = array_filter($this->source->methods()['__construct'] ?? [], static fn (MemberData $member): bool => $member->class === $name);
            $isInherited = !isset($seen[$name]) && count($declarations) === 1 && $declarations[0] instanceof Stmt\Class_ && $declarations[0]->getTraitUses() === [] && $own === [];
            $seen[$name] = true;
            $name = $isInherited ? $declarations[0]->extends?->toLowerString() : null;
        }

        return $name;
    }

    /**
     * Resolves the name of a class in code.
     *
     * @param Node\Name $name Name.
     * @param string $class Class-like containing it.
     * @return string|null Lower-case name, or null when it is not certain.
     */
    private function resolved(Node\Name $name, string $class): ?string
    {
        $declaration = $this->source->classes()[$class][0] ?? null;

        return match ($name->toLowerString()) {
            'self', 'static' => null,
            'parent' => $declaration instanceof Stmt\Class_ ? $declaration->extends?->toLowerString() : null,
            default => $name->toLowerString(),
        };
    }
}
