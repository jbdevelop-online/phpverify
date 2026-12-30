<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Escape;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PHPVerify\Analysis\Escape\Data\MemberData;

/**
 * What code does with exceptions that it does with no other object, so that ObjectFlow can follow them.
 *
 * An exception holds the arguments of the calls that ran when it was made, as a property would. Only PHP's own methods
 * and what they return are known to tell nothing about these. Code outside the source may be given an exception, as a
 * logger is, unless the source uses what it returns: like any code there, it must not hand the exception back in a
 * value whose type does not tell so.
 */
final readonly class ExceptionUse
{
    /** Functions of PHP that return a text, a number or a truth about an object and none of its content. */
    private const array DESCRIBING = [
        'get_class', 'get_parent_class', 'get_debug_type', 'gettype', 'is_a', 'is_subclass_of', 'is_object', 'is_array', 'is_string', 'is_null', 'is_scalar', 'is_callable',
        'method_exists', 'property_exists', 'class_implements', 'class_parents', 'class_uses', 'spl_object_id', 'spl_object_hash', 'strval', 'sprintf', 'printf', 'error_log', 'print_r', 'var_dump', 'var_export', 'json_encode',
    ];

    /** Types of results that admit an exception, or an array with one. */
    private const array OPEN = ['mixed', 'object', 'iterable', 'callable', 'array'];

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
     * Tells whether the place of an exception throws it, describes it or gives it to code outside the source for good.
     *
     * @param Expr $value Exception.
     * @param list<Node> $parents Nodes it is in, the closest first.
     * @param \Closure(Expr): (string|null) $classOf Returns the class that the receiver of a call certainly has.
     * @param string $class Class-like whose code this is.
     * @return bool False when another rule has to tell.
     */
    public function isKept(Expr $value, array $parents, \Closure $classOf, string $class): bool
    {
        if (($parents[0] ?? null) instanceof Expr\Throw_ || (($parents[0] ?? null) instanceof Stmt\Return_ && $this->isUnused($parents, $class))) {
            return true;
        }
        $inArray = false;
        while (($parents[0] ?? null) instanceof Node\ArrayItem && !$parents[0]->byRef && $parents[0]->value === $value && ($parents[1] ?? null) instanceof Expr\Array_) {
            $value = $parents[1];
            $parents = array_slice($parents, 2);
            $inArray = true;
        }
        $call = $parents[1] ?? null;
        if (!($parents[0] ?? null) instanceof Node\Arg || $parents[0]->unpack || !$call instanceof Expr\CallLike) {
            return false;
        }
        if ($call instanceof Expr\FuncCall && !$inArray && in_array($this->undeclared($call), self::DESCRIBING, true)) {
            return true;
        }
        if ($this->constructsException($call, $class)) {
            return !$inArray;
        }

        return $this->isOutside($call, $classOf, $class) && $this->isUnused(array_slice($parents, 2), $class);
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
     * Tells whether a call runs a constructor of an exception that the source does not declare, which keeps the previous one.
     *
     * @param Expr\CallLike $call Call.
     * @param string $class Class-like whose code this is.
     * @return bool True for such a class, also as the parent.
     */
    private function constructsException(Expr\CallLike $call, string $class): bool
    {
        $isConstructor = $call instanceof Expr\New_ || ($call instanceof Expr\StaticCall && $call->name instanceof Node\Identifier && $call->name->toLowerString() === '__construct');
        $name = $isConstructor && $call->class instanceof Node\Name ? $this->resolved($call->class, $class) : null;

        return $name !== null && !isset($this->source->classes()[$name]) && $this->family->creates(new Node\Name($name), '');
    }

    /**
     * Tells whether a call certainly runs code that neither the source nor PHP declares.
     *
     * @param Expr\CallLike $call Call.
     * @param \Closure(Expr): (string|null) $classOf Returns the class that the receiver of a call certainly has.
     * @param string $class Class-like whose code this is.
     * @return bool True for a function that is not known, and for a class in a namespace, where PHP has none that keep objects.
     */
    private function isOutside(Expr\CallLike $call, \Closure $classOf, string $class): bool
    {
        if ($call instanceof Expr\FuncCall) {
            $name = $this->undeclared($call);

            return $name !== null && !(function_exists($name) && (new \ReflectionFunction($name))->isInternal());
        }
        $receiver = match (true) {
            $call instanceof Expr\StaticCall && $call->class instanceof Node\Name => $this->resolved($call->class, $class),
            $call instanceof Expr\MethodCall, $call instanceof Expr\NullsafeMethodCall => $classOf($call->var),
            default => null,
        };

        return $receiver !== null && str_contains($receiver, '\\') && !isset($this->source->classes()[$receiver]);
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
     * Tells whether nothing can come back from a call.
     *
     * @param list<Node> $parents Nodes the call is in.
     * @param string $class Class-like whose code this is.
     * @return bool True when its result is dropped or returned as a type that is no exception and no array.
     */
    private function isUnused(array $parents, string $class): bool
    {
        if (($parents[0] ?? null) instanceof Stmt\Expression) {
            return true;
        }
        $function = ($parents[0] ?? null) instanceof Stmt\Return_ ? current(array_filter($parents, static fn (Node $parent): bool => $parent instanceof Node\FunctionLike)) : false;
        $type = $function === false ? null : $function->getReturnType();

        return $type !== null && !$this->family->isNamedBy($type, $class)
            && (new NodeFinder())->findFirst([$type], static fn (Node $part): bool => ($part instanceof Node\Identifier && in_array($part->toLowerString(), self::OPEN, true)) || ($part instanceof Node\Name && in_array($part->toLowerString(), ['traversable', 'iterator', 'generator', 'arrayaccess'], true))) === null;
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
