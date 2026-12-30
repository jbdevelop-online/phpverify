<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Escape;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PHPVerify\Analysis\Escape\Data\CodeUnitData;
use PHPVerify\Analysis\Escape\Data\MemberData;
use PHPVerify\Analysis\Escape\Data\ReleaseEffectsData;
use PHPVerify\Analysis\Heap\InvocationReader;
use PHPVerify\Analysis\Heap\PropertyWriteScanner;
use PHPVerify\Analysis\SourcePlace;
use PHPVerify\Contract\FunctionNameResolver;

/**
 * Finds what the destructors of a source may change, following the calls they make.
 *
 * Nothing can use a destroyed object any more, so what its destructor does to its own properties does not matter unless
 * one of them may be a reference. Of other writes the names of the properties are recorded. Where the code calls
 * something the source does not declare, other than functions of PHP, or may throw, its effects are not known.
 */
final class DestructorAnalysis
{
    /** Functions of PHP that convert no argument, so that they call no method of an object given to them. */
    private const array DIRECT = ['fclose', 'pclose', 'closedir', 'proc_close', 'curl_close', 'curl_multi_close', 'fflush', 'flock', 'feof', 'is_resource', 'is_object', 'is_null', 'is_array', 'is_string', 'is_int', 'is_float', 'is_bool'];

    /** Functions of PHP that run code registered elsewhere, or that throw. */
    private const string RUNNING = '/^(ob_|session_|spl_autoload|header_register|output_|assert$|trigger_error$|user_error$|class_alias$|curl_exec$|curl_multi_exec$|xml_parse|pcntl_)/';

    /** Functions registering code that other functions of PHP then run. */
    private const array REGISTERING = ['set_error_handler', 'ob_start', 'stream_wrapper_register', 'stream_register_wrapper', 'stream_filter_register', 'session_set_save_handler', 'register_tick_function', 'stream_context_set_params'];

    /** Methods PHP calls where the code shows no call. */
    private const array IMPLICIT = ['__get', '__set', '__isset', '__unset', '__tostring', '__clone', '__sleep', '__wakeup', '__serialize', '__unserialize', '__debuginfo', '__invoke', '__set_state', 'offsetget', 'offsetset', 'offsetexists', 'offsetunset', 'getiterator', 'current', 'key', 'next', 'rewind', 'valid', 'count', 'jsonserialize', 'serialize', 'unserialize', 'compare'];

    /** Syntax that by itself converts, compares, iterates or copies no value. */
    private const array PLAIN = [
        Expr\Variable::class, Expr\PropertyFetch::class, Expr\StaticPropertyFetch::class, Expr\Assign::class, Expr\BooleanNot::class, Expr\BinaryOp\BooleanAnd::class, Expr\BinaryOp\BooleanOr::class, Expr\BinaryOp\LogicalAnd::class, Expr\BinaryOp\LogicalOr::class, Expr\Isset_::class, Expr\Empty_::class, Expr\ClassConstFetch::class,
        Expr\BinaryOp\Identical::class, Expr\BinaryOp\NotIdentical::class, Expr\Instanceof_::class, Expr\ConstFetch::class, Expr\Array_::class, Expr\PreInc::class, Expr\PreDec::class, Expr\PostInc::class, Expr\PostDec::class,
        Expr\FuncCall::class, Expr\MethodCall::class, Expr\NullsafeMethodCall::class, Expr\StaticCall::class,
        Node\Scalar\Int_::class, Node\Scalar\Float_::class, Node\Scalar\String_::class, Node\ArrayItem::class, Node\Arg::class,
        Stmt\ClassMethod::class, Stmt\Expression::class, Stmt\If_::class, Stmt\Else_::class, Stmt\ElseIf_::class, Stmt\Return_::class, Stmt\Nop::class, Stmt\Block::class, Stmt\Unset_::class,
        Node\Name::class, Node\Name\FullyQualified::class, Node\Name\Relative::class, Node\Identifier::class, Node\VarLikeIdentifier::class,
    ];

    private readonly MethodResolver $receivers;

    private string|false|null $registering = null;

    /** @var list<ReleaseEffectsData>|null */
    private ?array $effects = null;

    /** @var array<string, true>|null Properties that may be references, by name; an empty name when elements of arrays may be. */
    private ?array $references = null;

    /**
     * @param SourceCode $source Analysed source.
     * @param \Closure(string, string): ?string $unseenOverride Explains which code outside the source may replace a method of a class, both by lower-case name, or returns null.
     * @param PropertyWriteScanner $writes Tells which nodes write properties.
     * @param InvocationReader $invocations Tells what PHP calls.
     */
    public function __construct(
        private readonly SourceCode $source,
        private readonly \Closure $unseenOverride,
        private readonly PropertyWriteScanner $writes = new PropertyWriteScanner(),
        private readonly InvocationReader $invocations = new InvocationReader(),
    ) {
        $this->receivers = new MethodResolver($source);
    }

    /** @return list<ReleaseEffectsData> What each destructor of the source may do. */
    public function effects(): array
    {
        return $this->effects ??= array_map($this->effectsOf(...), $this->source->methods()['__destruct'] ?? []);
    }

    /**
     * Follows one destructor.
     *
     * @param MemberData $destructor Destructor.
     * @return ReleaseEffectsData Its effects.
     */
    private function effectsOf(MemberData $destructor): ReleaseEffectsData
    {
        $pending = [[$destructor, true]];
        $seen = $written = [];
        $isEmpty = $destructor->hasUnit;
        while ($pending !== []) {
            [$member, $isOwn] = array_shift($pending);
            $key = "{$member->class}::{$member->name}" . ($isOwn ? '' : '()');
            if (isset($seen[$key]) || $member->isAbstract) {
                continue;
            }
            $seen[$key] = true;
            $function = $member->hasUnit ? $this->declaration($member) : null;
            if ($function === null) {
                return new ReleaseEffectsData($this->nameOf($destructor), false, "runs {$key}, which is not declared exactly once outside of other code", []);
            }
            $isEmpty = $isEmpty && array_filter($function->stmts ?? [], static fn (Node $statement): bool => !$statement instanceof Stmt\Nop) === [];
            foreach ((new NodeFinder())->findInstanceOf([...array_filter(array_map(static fn (Node\Param $parameter): ?Expr => $parameter->default, $function->params)), ...$function->stmts ?? []], Node::class) as $node) {
                $obstacle = $this->obstacle($node);
                $calls = $obstacle === null ? $this->called($node, $member->class, $function, $isOwn) : [];
                if ($obstacle !== null || $calls === null) {
                    return new ReleaseEffectsData($this->nameOf($destructor), false, ($obstacle ?? 'calls what the analysed source does not declare with certainty') . ' at ' . SourcePlace::of($node), []);
                }
                array_push($pending, ...$calls);
                foreach ($this->written($node) as $property) {
                    if ($this->mayBeReference($property, $node)) {
                        return new ReleaseEffectsData($this->nameOf($destructor), false, 'writes a property that may be a reference at ' . SourcePlace::of($node), []);
                    }
                    if (!$this->isOwn($property, $isOwn)) {
                        $written[$property->name instanceof Node\Identifier ? $property->name->toString() : ''] ??= $node;
                    }
                }
            }
        }

        return new ReleaseEffectsData($this->nameOf($destructor), $isEmpty, null, $written);
    }

    /**
     * Finds the declaration of a function or method.
     *
     * @param MemberData $member Function or method that is a unit.
     * @return Stmt\Function_|Stmt\ClassMethod|null Declaration, or null when there are several.
     */
    private function declaration(MemberData $member): Stmt\Function_|Stmt\ClassMethod|null
    {
        $units = array_values(array_filter($this->source->units(), static fn (CodeUnitData $unit): bool => $unit->isFunction && $unit->class === $member->class && $unit->function === $member->name));
        $node = count($units) === 1 ? $units[0]->nodes()[0] : null;

        return $node instanceof Stmt\Function_ || $node instanceof Stmt\ClassMethod ? $node : null;
    }

    /**
     * Explains why the effects of a node cannot be told from the code it names.
     *
     * @param Node $node Any node.
     * @return string|null Clause, or null.
     */
    private function obstacle(Node $node): ?string
    {
        return match (true) {
            $node instanceof Expr\Throw_ => 'may throw an exception',
            $node instanceof Expr\Eval_, $node instanceof Expr\Include_ => 'runs code that is not in the source',
            $node instanceof Stmt\ClassLike, $node instanceof Stmt\Function_ => 'declares other code',
            $this->writes->reachesUnnamed($node) => 'may change properties it does not name',
            array_filter($this->invocations->read($node), static fn ($invocation): bool => !$invocation->callable instanceof Expr\Closure && !$invocation->callable instanceof Expr\ArrowFunction) !== [] => 'makes PHP call a callable',
            ($node instanceof Expr\FuncCall || $node instanceof Stmt\Echo_ || $node instanceof Expr\Print_) && $this->registering() !== null => "may run code registered through {$this->registering()}()",
            default => null,
        };
    }

    /**
     * Names a function by which the source registers code that functions of PHP run.
     *
     * @return string|null Name, or null when it uses none.
     */
    private function registering(): ?string
    {
        $uses = fn (string $name): bool => isset($this->source->strings()[$name]) || array_filter($this->source->units(), static fn (CodeUnitData $unit): bool => isset($unit->members[$name])) !== [];
        $this->registering ??= array_values(array_filter(self::REGISTERING, $uses))[0] ?? false;

        return $this->registering === false ? null : $this->registering;
    }

    /**
     * Lists the declared code a node may run. An unqualified function in a namespace is one for certain only after its name is resolved.
     *
     * @param Node $node Any node.
     * @param string $class Class-like whose code contains it.
     * @param Stmt\Function_|Stmt\ClassMethod $function Function containing it.
     * @param bool $isOwn Whether `$this` is the destroyed object.
     * @return list<array{MemberData, bool}>|null Functions and methods, each with whether its `$this` is the destroyed object or a new one; null when it may run other code.
     */
    private function called(Node $node, string $class, Stmt\Function_|Stmt\ClassMethod $function, bool $isOwn): ?array
    {
        if ($node instanceof Expr\CallLike && $node->isFirstClassCallable()) {
            return null;
        }
        $implicit = array_map(static fn (MemberData $member): array => [$member, false], array_merge(...array_map(fn (string $name): array => $this->source->methods()[$name] ?? [], self::IMPLICIT)));
        $converted = $this->converts($node) ? $implicit : [];
        if ($node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall || $node instanceof Expr\StaticCall || $node instanceof Expr\New_) {
            $receiver = $this->receivers->receiver($node, $class, $function);
            $method = $node instanceof Expr\New_ ? '__construct' : ($node->name instanceof Node\Identifier ? $node->name->toLowerString() : '');
            if ($receiver === null || ($this->source->classes()[$receiver][0] ?? null) instanceof Stmt\Trait_) {
                return null;
            }
            $family = new ClassFamily($this->source, $receiver);
            $keepsReceiver = match (true) {
                $node instanceof Expr\New_ => true,
                $node instanceof Expr\StaticCall => $isOwn,
                default => $isOwn && $node->var instanceof Expr\Variable && $node->var->name === 'this',
            };
            $methods = array_values(array_filter($this->source->methods()[$method] ?? [], static fn (MemberData $member): bool => $family->runs($member->class)));
            $isExact = ($node instanceof Expr\New_ || $node instanceof Expr\StaticCall) && $node->class instanceof Node\Name && $node->class->toLowerString() !== 'static';
            if (!$isExact && !$this->isFixed($receiver, $methods) && ($this->unseenOverride)($receiver, $method) !== null) {
                return null;
            }

            return [...array_map(static fn (MemberData $member): array => [$member, $keepsReceiver], $methods), ...$converted];
        }
        if ($node instanceof Expr\PropertyFetch || $node instanceof Expr\NullsafePropertyFetch) {
            $declared = $node->name instanceof Node\Identifier ? $this->source->properties()[$node->name->toString()] ?? [] : array_merge(...array_values($this->source->properties()));
            $hasHooks = array_filter($declared, static fn (MemberData $member): bool => !$member->hasUnit) !== [];

            return $hasHooks ? null : ($this->isDeclared($node, $class) ? [] : $implicit);
        }
        if (!$node instanceof Expr\FuncCall) {
            return in_array($node::class, self::PLAIN, true) ? $converted : $implicit;
        }
        $namespaced = $node->name->getAttribute('namespacedName');
        $name = match (true) {
            $namespaced instanceof Node\Name && isset($this->source->functions()[$namespaced->toLowerString()]) => $namespaced->toLowerString(),
            $node->name instanceof Node\Name\FullyQualified || ($node->name instanceof Node\Name && !$node->name->hasAttribute('namespacedName')) => $node->name->toLowerString(),
            default => '',
        };
        if (isset($this->source->functions()[$name])) {
            return [...array_map(static fn (MemberData $member): array => [$member, false], $this->source->functions()[$name]), ...$converted];
        }

        return match (true) {
            FunctionNameResolver::assumedUndeclaredIn([$node]) !== [] || !function_exists($name) || !(new \ReflectionFunction($name))->isInternal() || preg_match(self::RUNNING, $name) === 1 => null,
            in_array($name, self::DIRECT, true) => [],
            default => $implicit,
        };
    }

    /**
     * Tells whether no subclass can put another method in the place of one.
     *
     * @param string $class Lower-case name of the class of the receiver.
     * @param list<MemberData> $methods Methods of this name in the class and those related to it.
     * @return bool True for a final class and for a method of the class that is private or final.
     */
    private function isFixed(string $class, array $methods): bool
    {
        $declaration = $this->source->classes()[$class][0] ?? null;
        foreach ($methods as $member) {
            $method = $member->class === $class && $member->hasUnit ? $this->declaration($member) : null;
            if ($method instanceof Stmt\ClassMethod && ($method->isPrivate() || $method->isFinal())) {
                return true;
            }
        }

        return $declaration instanceof Stmt\Class_ && $declaration->isFinal();
    }

    /**
     * Names the class-like declaring a destructor.
     *
     * @param MemberData $destructor Destructor.
     * @return string Name as declared, or a description where there is none.
     */
    private function nameOf(MemberData $destructor): string
    {
        $declaration = $this->source->classes()[$destructor->class][0] ?? null;

        return $declaration?->namespacedName?->toString() ?? $declaration?->name?->toString() ?? 'an anonymous class';
    }

    /**
     * Tells whether a declared type may convert a value that a node passes on, which calls a method of an object.
     *
     * @param Node $node Any node.
     * @return bool True for an assignment, a return and arguments whose value is no literal.
     */
    private function converts(Node $node): bool
    {
        $values = match (true) {
            $node instanceof Expr\Assign => $node->var instanceof Expr\Variable ? [] : [$node->expr],
            $node instanceof Stmt\Return_ => array_filter([$node->expr]),
            $node instanceof Expr\CallLike => array_map(static fn (Node\Arg $argument): Expr => $argument->value, $node->getArgs()),
            default => [],
        };

        return array_filter($values, static fn (Expr $value): bool => !$value instanceof Node\Scalar && !$value instanceof Expr\ConstFetch && !$value instanceof Expr\Array_) !== [];
    }

    /**
     * Tells whether a property is one that the class of `$this` declares, so that no method stands in for it.
     *
     * @param Expr\PropertyFetch|Expr\NullsafePropertyFetch $property Access.
     * @param string $class Class-like whose code contains it.
     * @return bool True for such a property.
     */
    private function isDeclared(Expr\PropertyFetch|Expr\NullsafePropertyFetch $property, string $class): bool
    {
        $declared = $property->name instanceof Node\Identifier ? $this->source->properties()[$property->name->toString()] ?? [] : [];

        return $property->var instanceof Expr\Variable && $property->var->name === 'this'
            && array_filter($declared, static fn (MemberData $member): bool => $member->class === $class) !== [];
    }

    /**
     * Lists the properties a node may write.
     *
     * @param Node $node Any node.
     * @return list<Expr\PropertyFetch|Expr\NullsafePropertyFetch|Expr\StaticPropertyFetch> Accesses in the places it writes, or passes to a call.
     */
    private function written(Node $node): array
    {
        if (!$this->writes->isWrite($node)) {
            return [];
        }
        $places = match (true) {
            $node instanceof Expr\AssignRef => [$node->var, $node->expr],
            $node instanceof Expr\Assign, $node instanceof Expr\AssignOp, $node instanceof Expr\PreInc, $node instanceof Expr\PostInc, $node instanceof Expr\PreDec, $node instanceof Expr\PostDec => [$node->var],
            $node instanceof Stmt\Unset_ => $node->vars,
            $node instanceof Stmt\Foreach_ => array_filter([$node->valueVar, $node->keyVar]),
            $node instanceof Expr\CallLike => $node->getArgs(),
            $node instanceof Node\ArrayItem => [$node->value],
            default => [],
        };

        return array_values((new NodeFinder())->find($places, static fn (Node $place): bool => $place instanceof Expr\PropertyFetch || $place instanceof Expr\NullsafePropertyFetch || $place instanceof Expr\StaticPropertyFetch));
    }

    /**
     * Tells whether a property belongs to the destroyed object, or to no object.
     *
     * @param Expr\PropertyFetch|Expr\NullsafePropertyFetch|Expr\StaticPropertyFetch $property Access.
     * @param bool $isOwn Whether `$this` is the destroyed object.
     * @return bool True when it does.
     */
    private function isOwn(Expr\PropertyFetch|Expr\NullsafePropertyFetch|Expr\StaticPropertyFetch $property, bool $isOwn): bool
    {
        return $property instanceof Expr\StaticPropertyFetch || ($isOwn && $property->var instanceof Expr\Variable && $property->var->name === 'this');
    }

    /**
     * Tells whether writing a property may write something else that a reference makes the same.
     *
     * @param Expr\PropertyFetch|Expr\NullsafePropertyFetch|Expr\StaticPropertyFetch $property Access.
     * @param Node $write Node writing it.
     * @return bool True when the source makes references of properties of that name, or of elements where one of these is written.
     */
    private function mayBeReference(Expr\PropertyFetch|Expr\NullsafePropertyFetch|Expr\StaticPropertyFetch $property, Node $write): bool
    {
        $this->references ??= $this->references();
        $target = $write instanceof Expr\Assign || $write instanceof Expr\AssignOp ? $write->var : null;
        $isWhole = $target === $property || ($target instanceof Expr\ArrayDimFetch && $target->dim === null && $target->var === $property) || $write instanceof Stmt\Unset_;
        $name = $property->name instanceof Node\Identifier ? $property->name->toString() : null;

        return $this->references !== [] && ($name === null || isset($this->references[$name]) || (!$isWhole && isset($this->references[''])));
    }

    /**
     * Finds the properties the source makes references of.
     *
     * @return array<string, true> Names; an empty one when it makes references of elements, of variables in arrays or of computed properties.
     */
    private function references(): array
    {
        $names = [];
        $finder = new NodeFinder();
        foreach ($this->source->units() as $unit) {
            foreach ($finder->findInstanceOf($unit->nodes(), Node::class) as $node) {
                $places = match (true) {
                    $node instanceof Expr\AssignRef => [$node->var, $node->expr],
                    $node instanceof Node\ArrayItem && $node->byRef => [$node, $node->value],
                    $node instanceof Stmt\Foreach_ && $node->byRef => [$node->valueVar],
                    $node instanceof Node\Param && $node->byRef && $node->isPromoted() => [$node->var],
                    default => [],
                };
                foreach ($finder->findInstanceOf($places, Node::class) as $place) {
                    $names += match (true) {
                        $place instanceof Expr\PropertyFetch, $place instanceof Expr\NullsafePropertyFetch, $place instanceof Expr\StaticPropertyFetch => [$place->name instanceof Node\Identifier ? $place->name->toString() : '' => true],
                        $place instanceof Expr\ArrayDimFetch, $place instanceof Node\ArrayItem => ['' => true],
                        $place instanceof Expr\Variable && $node instanceof Node\Param && is_string($place->name) => [$place->name => true],
                        default => [],
                    };
                }
            }
        }

        return $names;
    }
}
