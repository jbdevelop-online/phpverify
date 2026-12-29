<?php

declare(strict_types=1);

namespace PHPVerify\Verification;

use PhpParser\Modifiers;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PHPVerify\Analysis\Compiler\Rule\CallResultRule;
use PHPVerify\Analysis\Enum\VisibilityEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Policy\FunctionCallPolicy;
use PHPVerify\Contract\ClassHierarchy;
use PHPVerify\Ensures;
use PHPVerify\Modifies;
use PHPVerify\Requires;
use PHPVerify\Throws;

/**
 * Unconditionally declared functions and static methods of classes and enums of the name-resolved source, and the calls that certainly invoke them.
 *
 * Only top-level functions and the static methods of top-level classes are indexed; a name declared twice
 * is ambiguous and never resolved.
 */
class DeclarationRegistry
{
    /** @var array<string, Stmt\Function_|null> */
    private array $declaredFunctions = [];

    /** @var array<string, array<string, Stmt\ClassMethod|null>> */
    private array $methods = [];

    /** @var array<int, string> */
    private array $classOfMethod = [];

    /** @var array<int, true> Object ids of the methods that traits declare. */
    private array $traitMethods = [];

    /** @var array<string, Stmt\ClassMethod|null> */
    private array $implicitConstructors = [];

    /**
     * @param list<Node> $nodes Name-resolved top-level nodes of the source.
     * @param FunctionCallPolicy $functions Policy deciding which name a call certainly invokes.
     * @param ClassHierarchy $hierarchy Inheritance between the classes of the source.
     */
    public function __construct(array $nodes, private readonly FunctionCallPolicy $functions, private readonly ClassHierarchy $hierarchy)
    {
        foreach ($nodes as $node) {
            $this->index($node);
        }
    }

    /**
     * Returns the declaration a call certainly invokes, honouring method visibility.
     *
     * @param Expr $call Function or static method call.
     * @param Stmt\Function_|Stmt\ClassMethod $caller Declaration containing the call.
     * @return Stmt\Function_|Stmt\ClassMethod|null Callee, or null when it is not certain or not declared in the source.
     */
    public function resolve(Expr $call, Stmt\Function_|Stmt\ClassMethod $caller): Stmt\Function_|Stmt\ClassMethod|null
    {
        if ($call instanceof Expr\FuncCall) {
            $name = $this->functions->declaredFunction($call);

            return $name === null ? null : $this->declaredFunctions[$name] ?? null;
        }

        $callerClass = $caller instanceof Stmt\ClassMethod ? $this->classOf($caller) : null;
        $target = $call instanceof Expr\StaticCall ? $this->functions->staticMethod($call, $callerClass) : null;
        $method = $target === null ? null : $this->staticMethod(...$target);

        return $method !== null && $this->accessible($method, $this->classOf($method) ?? $target[0], $caller) ? $method : null;
    }

    /**
     * Finds the static method a class has under a name, unless a trait may provide another one.
     *
     * @param string $class Lower-case fully qualified class name.
     * @param string $name Lower-case method name.
     * @return Stmt\ClassMethod|null Method the class declares or inherits, or null when that is not certain or it is not static.
     */
    private function staticMethod(string $class, string $name): ?Stmt\ClassMethod
    {
        foreach ([$class, ...$this->hierarchy->ancestors($class)] as $declaring) {
            if (array_key_exists($name, $this->methods[$declaring] ?? [])) {
                return $this->methods[$declaring][$name];
            }
            if ($this->hierarchy->declaration($declaring)?->getTraitUses() !== []) {
                return null;
            }
        }

        return null;
    }

    /**
     * Tells whether PHP lets a declaration call a method, constructors included: a public method from anywhere, a
     * private one only from its own class, a protected one also from classes related to it by inheritance.
     *
     * @param Stmt\ClassMethod $method Called method.
     * @param string $class Lower-case fully qualified name of the class declaring the method.
     * @param Stmt\Function_|Stmt\ClassMethod $caller Declaration containing the call.
     * @return bool True when the call is allowed.
     */
    public function accessible(Stmt\ClassMethod $method, string $class, Stmt\Function_|Stmt\ClassMethod $caller): bool
    {
        $scope = $caller instanceof Stmt\ClassMethod ? $this->classOf($caller) : null;

        return VisibilityEnum::of($method)->admits($class, $scope, isset($this->hierarchy->family($scope)[$class]));
    }

    /**
     * Lists the declarations a function's body may call, for ordering verification callees first.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Declaration to inspect.
     * @return list<Stmt\Function_|Stmt\ClassMethod> Distinct resolvable callees, in order of first call.
     */
    public function callees(Stmt\Function_|Stmt\ClassMethod $function): array
    {
        $calls = (new NodeFinder())->find($function->stmts ?? [], static fn (Node $node): bool => $node instanceof Expr && CallResultRule::isCall($node));
        $callees = [];
        foreach ($calls as $call) {
            $callee = $call instanceof Expr ? $this->resolve($call, $function) : null;
            if ($callee !== null) {
                $callees[spl_object_id($callee)] = $callee;
            }
        }

        return array_values($callees);
    }

    /**
     * Returns the lower-case fully qualified name of the class declaring a method.
     *
     * @param Stmt\ClassMethod $method Method declaration.
     * @return string|null Class name, or null when the method is not declared in an indexed class.
     */
    public function classOf(Stmt\ClassMethod $method): ?string
    {
        return $this->classOfMethod[spl_object_id($method)] ?? null;
    }

    /**
     * Returns the class declaring a method whose contract is to be verified.
     *
     * @param Stmt\ClassMethod $method Method declaration.
     * @return string Lower-case fully qualified class name.
     * @throws UnsupportedException When it is declared in a trait, or in a class without a name or one declared conditionally.
     */
    public function declaringClass(Stmt\ClassMethod $method): string
    {
        return $this->classOf($method) ?? throw new UnsupportedException(isset($this->traitMethods[spl_object_id($method)])
            ? 'Unsupported method of a trait: what it does depends on the class that uses it.'
            : 'Unsupported method of an anonymous class or of a class declared inside a function or condition: only classes that are certainly declared under one name are analysed.');
    }

    /**
     * Returns the constructor that stands for creating objects of a class that declares none.
     *
     * It passes its arguments to the inherited constructor, if there is one, whose preconditions, changes and exceptions
     * it repeats, and has the postcondition `true`. So verifying it tells whether the defaults and the inherited
     * constructor establish what every constructor must.
     *
     * @param string $class Lower-case fully qualified class name.
     * @return Stmt\ClassMethod|null Constructor that no source declares, or null when the class declares one or it is not certain which one it inherits.
     */
    public function implicitConstructor(string $class): ?Stmt\ClassMethod
    {
        if (!array_key_exists($class, $this->implicitConstructors)) {
            $this->implicitConstructors[$class] = $this->createConstructor($class);
        }

        return $this->implicitConstructors[$class];
    }

    /**
     * Creates the constructor of a class that declares none.
     *
     * @param string $class Lower-case fully qualified class name.
     * @return Stmt\ClassMethod|null Constructor, or null when the class declares one or it is not certain which one it inherits.
     */
    private function createConstructor(string $class): ?Stmt\ClassMethod
    {
        $declaration = $this->hierarchy->declaration($class);
        $inherited = null;
        foreach ([$class, ...$this->hierarchy->ancestors($class)] as $ancestor) {
            $inherited ??= $this->hierarchy->declaration($ancestor)?->getMethod('__construct');
            if ($inherited === null && $this->hierarchy->declaration($ancestor)?->getTraitUses() !== []) {
                return null;
            }
        }
        if ($declaration === null || $declaration->getMethod('__construct') !== null || $inherited?->isPrivate() === true || ($inherited === null && $this->hierarchy->unknownAncestor($class) !== null)) {
            return null;
        }

        $established = new Node\AttributeGroup([new Node\Attribute(new Node\Name\FullyQualified(Ensures::class), [new Node\Arg(new Node\Scalar\String_('true'))])]);
        $repeated = array_map(static fn (string $attribute): string => strtolower($attribute), [Requires::class, Throws::class, Modifies::class]);
        $attributes = array_filter(array_merge(...array_map(static fn (Node\AttributeGroup $group): array => $group->attrs, $inherited->attrGroups ?? [])), static fn (Node\Attribute $attribute): bool => in_array($attribute->name->toLowerString(), $repeated, true));
        $parameters = array_map(static fn (Node\Param $parameter): Node\Param => new Node\Param($parameter->var, $parameter->default, $parameter->type, $parameter->byRef, $parameter->variadic, $parameter->getAttributes()), $inherited->params ?? []);
        $call = new Expr\StaticCall(new Node\Name('parent'), '__construct', array_map(static fn (Node\Param $parameter): Node\Arg => new Node\Arg($parameter->var), $parameters));
        $lines = ['startLine' => $declaration->getStartLine(), 'endLine' => $declaration->getStartLine()];
        $constructor = new Stmt\ClassMethod('__construct', [
            'flags' => $inherited === null ? Modifiers::PUBLIC : $inherited->flags & Modifiers::VISIBILITY_MASK,
            'attrGroups' => [$established, ...array_map(static fn (Node\Attribute $attribute): Node\AttributeGroup => new Node\AttributeGroup([$attribute]), array_values($attributes))],
            'params' => $parameters,
            'stmts' => $inherited === null ? [] : [new Stmt\Expression($call, $lines)],
        ], $lines);
        if ($inherited?->getDocComment() !== null) {
            $constructor->setDocComment($inherited->getDocComment());
        }
        $this->classOfMethod[spl_object_id($constructor)] = $class;

        return $constructor;
    }

    /**
     * Indexes one top-level node.
     *
     * @param Node $node Top-level node or namespace member.
     */
    private function index(Node $node): void
    {
        match (true) {
            $node instanceof Stmt\Namespace_ => array_map($this->index(...), $node->stmts),
            $node instanceof Stmt\Function_ && $node->namespacedName !== null => $this->addFunction($node->namespacedName->toLowerString(), $node),
            ($node instanceof Stmt\Class_ || $node instanceof Stmt\Enum_) && $node->namespacedName !== null => $this->addClass($node->namespacedName->toLowerString(), $node),
            $node instanceof Stmt\Trait_ => $this->traitMethods += array_fill_keys(array_map(spl_object_id(...), $node->getMethods()), true),
            default => null,
        };
    }

    /**
     * Records a function, marking a repeated name as ambiguous.
     *
     * @param string $name Lower-case fully qualified name.
     * @param Stmt\Function_ $function Declaration.
     */
    private function addFunction(string $name, Stmt\Function_ $function): void
    {
        $this->declaredFunctions[$name] = array_key_exists($name, $this->declaredFunctions) ? null : $function;
    }

    /**
     * Records the methods of a class or enum; only static methods can be resolved, but every method knows its class.
     *
     * @param string $class Lower-case fully qualified class name.
     * @param Stmt\Class_|Stmt\Enum_ $declaration Class or enum declaration.
     */
    private function addClass(string $class, Stmt\Class_|Stmt\Enum_ $declaration): void
    {
        $ambiguous = array_key_exists($class, $this->methods);
        $this->methods[$class] ??= [];
        foreach ($declaration->getMethods() as $method) {
            $this->classOfMethod[spl_object_id($method)] = $class;
            $name = $method->name->toLowerString();
            $this->methods[$class][$name] = $ambiguous || !$method->isStatic() || array_key_exists($name, $this->methods[$class]) ? null : $method;
        }

        if ($ambiguous) {
            $this->methods[$class] = array_map(static fn (): null => null, $this->methods[$class]);
        }
    }
}
