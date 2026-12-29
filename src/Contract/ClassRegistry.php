<?php

declare(strict_types=1);

namespace PHPVerify\Contract;

use PhpParser\Node;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PHPVerify\Analysis\Data\ClassModelData;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\PropertyModelData;
use PHPVerify\Analysis\Enum\VisibilityEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Type\ClassModelsInterface;
use PHPVerify\Analysis\Type\EnumType;
use PHPVerify\Analysis\Type\ObjectType;
use PHPVerify\Analysis\Type\TypeInterface;
use PHPVerify\Analysis\Type\UnionType;
use PHPVerify\Contract\Data\ProjectEvidenceData;
use PHPVerify\Contract\Data\SignatureData;
use PHPVerify\Contract\PhpDoc\PhpDocReader;

/**
 * The classes declared in the analysed source, their models and the types of those whose objects can be passed around.
 *
 * Any object of a type may be handed to verified code, so a type needs a class whose subclasses are all known: another
 * one could override methods, or add property hooks or a destructor. The code of a class is analysed without that,
 * as far as it uses only what no subclass, parent or trait outside the analysis can change.
 */
class ClassRegistry implements ClassModelsInterface
{
    /** @var array<string, Stmt\Class_|null> */
    private array $declarations = [];

    /** @var array<int, string> */
    private array $classOfMethod = [];

    /** @var array<string, array<string, true>> */
    private array $classesByMethod = [];

    /** @var array<string, int> */
    private array $ids = [];

    /** @var array<string, Stmt\Interface_|null> */
    private array $interfaces = [];

    /** @var array<string, ClassModelData|UnsupportedException> */
    private array $models = [];

    /** @var array<string, string|null> */
    private array $obstacles = [];

    /** @var list<string>|null */
    private ?array $held = null;

    private readonly TypeMapper $types;

    private readonly ClassHierarchy $hierarchy;

    private readonly EnumRegistry $enums;

    private readonly ClassConstantRegistry $constants;

    /**
     * @param list<Node> $nodes Name-resolved top-level nodes of the source.
     * @param TypeMapper $types Maps declared property types; object types resolve against this registry.
     * @param PhpDocReader $documentation Reads `@var` types refining array properties.
     * @param ContractReader|null $contracts Reads class invariants; null reads none, so none is assumed or enforced.
     * @param EnumRegistry|null $enums Enums of the source; null indexes $nodes.
     * @param ProjectEvidenceData|null $outside What is known about other code; null knows nothing.
     */
    public function __construct(array $nodes, TypeMapper $types = new TypeMapper(), private readonly PhpDocReader $documentation = new PhpDocReader(), private readonly ?ContractReader $contracts = null, ?EnumRegistry $enums = null, ?ProjectEvidenceData $outside = null)
    {
        $this->enums = $enums ?? new EnumRegistry($nodes);
        $this->types = $types->withEnums($this->enums)->withClasses($this);
        foreach ($nodes as $node) {
            $this->index($node);
        }
        $this->hierarchy = new ClassHierarchy($nodes, $this->declarations, $outside ?? ProjectEvidenceData::none());
        $ambiguous = array_fill_keys(array_keys(array_intersect_key($this->declarations, $this->interfaces) + array_intersect_key($this->declarations + $this->interfaces, $this->enums->declarations())), null);
        $this->constants = new ClassConstantRegistry($ambiguous + $this->declarations + $this->interfaces + $this->enums->declarations());
    }

    /**
     * Tells whether the source declares any class or enum, so that analyses need a heap to call their methods.
     *
     * @return bool True when some class or enum is declared.
     */
    public function hasClasses(): bool
    {
        return $this->declarations !== [] || !$this->enums->isEmpty();
    }

    /**
     * Returns the enums of the source.
     *
     * @return EnumRegistry Enums, which property types may name.
     */
    public function enums(): EnumRegistry
    {
        return $this->enums;
    }

    /**
     * Returns the inheritance between the classes of the source.
     *
     * @return ClassHierarchy Hierarchy.
     */
    public function hierarchy(): ClassHierarchy
    {
        return $this->hierarchy;
    }

    /**
     * Returns the class constants of the source.
     *
     * @return ClassConstantRegistry Constants of classes, interfaces and enums.
     */
    public function constants(): ClassConstantRegistry
    {
        return $this->constants;
    }

    /**
     * Returns the exception classes of the source, which are modelled by their class alone.
     *
     * @return ThrowableRegistry Exception classes sharing this registry's declarations.
     */
    public function throwables(): ThrowableRegistry
    {
        return new ThrowableRegistry($this->declarations);
    }

    /** @inheritDoc */
    public function model(string $key): ClassModelData
    {
        $model = $this->models[$key] ??= $this->build($key);

        return $model instanceof UnsupportedException ? throw new UnsupportedException($model->getMessage(), previous: $model) : $model;
    }

    /** @inheritDoc */
    public function objectType(Name $name): ObjectType
    {
        $key = $name->toLowerString();
        $declaration = $this->declarations[$key] ?? null;
        $reason = match (true) {
            $name->isSpecialClassName() => "the relative class name {$name->toString()} is not supported",
            array_key_exists($key, $this->interfaces) => 'interface types are not supported, since implementations outside the analysed source could break their contracts',
            !array_key_exists($key, $this->declarations) => 'only classes declared in the analysed source are supported',
            $declaration === null => 'the class is declared more than once',
            default => $this->hiddenBehaviour($key) ?? $this->destruction($key),
        };
        if ($reason !== null) {
            throw new UnsupportedException("Unsupported class type {$name->toString()}: {$reason}.");
        }
        if ($this->held !== null) {
            $this->held[] = $key;

            return $this->receiverType($key);
        }
        if (!array_key_exists($key, $this->obstacles)) {
            $this->obstacles[$key] = $this->unsupportedState($key);
        }

        return $this->obstacles[$key] === null ? $this->receiverType($key) : throw new UnsupportedException($this->obstacles[$key]);
    }

    /**
     * Returns the type of `$this` in the code of a class, which needs no knowledge about its other objects.
     *
     * @param string $key Lower-case fully qualified class name.
     * @return ObjectType Object type.
     * @throws UnsupportedException When the source does not declare the class exactly once.
     */
    public function receiverType(string $key): ObjectType
    {
        if (!isset($this->declarations[$key])) {
            throw new UnsupportedException("Unsupported class type {$key}: " . (array_key_exists($key, $this->declarations) ? 'the class is declared more than once' : 'only classes declared in the analysed source are supported') . '.');
        }

        return new ObjectType($key, $this->className($this->declarations[$key]), $this);
    }

    /** @inheritDoc */
    public function descendants(string $key): array
    {
        return array_map($this->model(...), $this->hierarchy->descendants($key));
    }

    /**
     * Explains why code the analysis does not model may run when a property of an object is read or written, or may
     * change it: other subclasses, an unknown parent, traits, accessor methods or property hooks.
     *
     * @param string $key Lower-case fully qualified class name.
     * @return string|null Reason as a clause, or null when the declarations of the source tell everything.
     */
    private function hiddenBehaviour(string $key): ?string
    {
        $ancestors = $this->hierarchy->ancestors($key);
        foreach ([$key, ...$ancestors, ...$this->hierarchy->descendants($key)] as $class) {
            $declaration = $this->declarations[$class] ?? null;
            $reason = $declaration === null ? null : $this->unsupportedDeclaration($declaration);
            if ($reason !== null) {
                return $class === $key ? $reason : "{$reason}, as in its " . (in_array($class, $ancestors, true) ? 'parent ' : 'subclass ') . $this->className($declaration);
            }
        }
        $unknown = $this->hierarchy->unknownAncestor($key);
        $unseen = $unknown === null ? $this->hierarchy->unseenAccess($key) : null;

        return match (true) {
            $unknown !== null => "it extends {$unknown}, which the analysed source does not declare exactly once",
            $unseen !== null => "it is not final, and {$unseen}",
            default => null,
        };
    }

    /**
     * Explains why code may run when an object of a class ceases to exist.
     *
     * @param string $key Lower-case fully qualified class name.
     * @return string|null Reason as a clause, or null when the class, its ancestors and its known subclasses have no destructor.
     */
    private function destruction(string $key): ?string
    {
        foreach (array_keys($this->hierarchy->family($key)) as $class) {
            if (($this->declarations[$class] ?? null)?->getMethod('__destruct') !== null) {
                return 'magic method __destruct is not supported';
            }
        }

        return null;
    }

    /**
     * Fails for a function that works with modelled objects and may release an object whose destructor changes them.
     *
     * @param SignatureData $signature Signature of the function.
     * @throws UnsupportedException When a class of the source has a destructor and a parameter or a property of one may be any object.
     */
    public function assertReleasable(SignatureData $signature): void
    {
        $types = array_map(static fn (ExpressionData $parameter): TypeInterface => $parameter->sort, array_values($signature->parameters));
        $objects = array_filter(array_map(ObjectType::of(...), $types));
        foreach ($objects as $object) {
            array_push($types, ...array_map(static fn (PropertyModelData $property): TypeInterface => $property->type, $object->model()->slots()));
        }
        $destructors = $objects === [] || array_filter($types, UnionType::mayHoldAnyObject(...)) === []
            ? []
            : array_filter($this->declarations, static fn (?Stmt\ClassLike $class): bool => $class?->getMethod('__destruct') !== null);
        if ($destructors !== []) {
            throw new UnsupportedException('Unsupported values of any class beside modelled objects: releasing one may run ' . array_key_first($destructors) . '::__destruct(). Declare their types.');
        }
    }

    /**
     * Explains why objects of a class, or those they hold directly or through others, have state that cannot be modelled.
     *
     * @param string $key Lower-case fully qualified class name.
     * @return string|null Reason as a sentence, or null when every property is supported.
     */
    private function unsupportedState(string $key): ?string
    {
        $pending = [$key];
        $seen = [];
        while ($pending !== []) {
            $class = array_pop($pending);
            foreach (isset($seen[$class]) ? [] : array_keys($this->hierarchy->family($class)) as $related) {
                $declaration = $this->declarations[$related] ?? null;
                if ($declaration === null || isset($seen[$related])) {
                    continue;
                }
                $seen[$related] = true;
                $this->held = [];
                try {
                    $unsupported = $this->declaredProperties($related, $declaration)[1];
                    $pending = [...$pending, ...$this->held];
                } finally {
                    $this->held = null;
                }
                if ($unsupported !== []) {
                    return reset($unsupported);
                }
            }
        }

        return null;
    }

    /**
     * Lists the supported classes whose objects a function's verification may assume well-formed: those its signature
     * names, its receiver has or it creates, and the classes their properties hold.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Function declaration.
     * @return list<ClassModelData> Distinct models.
     */
    public function classesUsedBy(Stmt\Function_|Stmt\ClassMethod $function): array
    {
        return $this->reachableFrom($this->classesNamedBy($function));
    }

    /**
     * Lists the supported classes whose objects a function may handle: those it names, those in the signatures of
     * its callees, and those their properties hold.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Function declaration.
     * @param list<Stmt\Function_|Stmt\ClassMethod> $callees Functions and methods it may call.
     * @return list<ClassModelData> Models of the classes.
     */
    public function modelsUsedBy(Stmt\Function_|Stmt\ClassMethod $function, array $callees): array
    {
        $named = (new NodeFinder())->findInstanceOf([$function], Name::class);

        return $this->reachableFrom(array_merge(
            array_map(static fn (Name $name): string => $name->toLowerString(), $named),
            ...array_map($this->classesNamedBy(...), [$function, ...$callees]),
        ));
    }

    /**
     * Lists the classes a function's signature names, its receiver has or its body creates.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Function declaration.
     * @return list<string> Lower-case names, declared or not.
     */
    private function classesNamedBy(Stmt\Function_|Stmt\ClassMethod $function): array
    {
        $finder = new NodeFinder();
        $types = [...array_map(static fn (Node\Param $parameter): ?Node => $parameter->type, $function->params), $function->returnType];
        $names = $finder->findInstanceOf(array_values(array_filter($types)), Name::class);
        $created = array_map(static fn (Node\Expr\New_ $new): Node => $new->class, $finder->findInstanceOf($function->stmts ?? [], Node\Expr\New_::class));
        $classes = array_map(static fn (Name $name): string => $name->toLowerString(), array_values(array_filter([...$names, ...$created], static fn (Node $name): bool => $name instanceof Name)));
        $receiver = $function instanceof Stmt\ClassMethod && !$function->isStatic() ? $this->classDeclaring($function) : null;

        return $receiver === null ? $classes : [...$classes, $receiver];
    }

    /**
     * Lists the supported classes among names and those their properties hold, directly or through other objects.
     *
     * @param list<string> $pending Lower-case class names.
     * @return list<ClassModelData> Distinct models.
     */
    private function reachableFrom(array $pending): array
    {
        $models = [];
        $seen = [];
        while ($pending !== []) {
            $key = array_pop($pending);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $model = $this->supportedModel($key);
            $models = $model === null ? $models : [...$models, $model];
            $pending = [...$pending, ...$model === null ? [] : array_map(strval(...), array_keys($this->hierarchy->family($key)))];
            foreach ($model?->properties ?? [] as $property) {
                $held = ObjectType::of($property->type);
                if ($held !== null) {
                    $pending[] = $held->key;
                }
            }
        }

        return $models;
    }

    /**
     * Lists the instance methods a function's calls may invoke: every method of a class of the source with the name of
     * a method call or call of a parent method in its body or contract, and of enums, so that callers can verify them first.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Function declaration.
     * @return list<Stmt\ClassMethod> Instance methods other than the function itself.
     */
    public function methodsCalledBy(Stmt\Function_|Stmt\ClassMethod $function): array
    {
        $calls = [...(new NodeFinder())->findInstanceOf($function->stmts ?? [], Node\Expr\MethodCall::class), ...$this->contracts?->methodCalls($function) ?? []];
        $parents = (new NodeFinder())->find($function->stmts ?? [], static fn (Node $node): bool => $node instanceof Node\Expr\StaticCall && $node->class instanceof Name && $node->class->toLowerString() === 'parent');
        $names = array_unique(array_map(static fn (Node\Expr\MethodCall|Node\Expr\StaticCall $call): string => $call->name instanceof Node\Identifier ? $call->name->toLowerString() : '', [...$calls, ...$parents]));
        $methods = [];
        foreach ($names as $name) {
            foreach (array_keys($this->classesByMethod[$name] ?? []) as $key) {
                $method = $this->supportedModel($key)?->method($name);
                if ($method !== null && $method !== $function && !$method->isStatic()) {
                    $methods[] = $method;
                }
            }
            $methods = [...$methods, ...array_filter($this->enums->methodsNamed($name), static fn (Stmt\ClassMethod $method): bool => $method !== $function && !$method->isStatic())];
        }

        return array_values($methods);
    }

    /**
     * Returns the instance method of its class that a call on a value of a type names. Unless it is private or final,
     * a subclass may override it: overriding() tells by which.
     *
     * @param TypeInterface $receiver Type of the receiver, looking through a nullable type.
     * @param string $name Method name in any case.
     * @param string|null $from Lower-case name of the class whose code calls, whose own private methods come first.
     * @return Stmt\ClassMethod|null Method, or null when the type has no such method that is not static or a constructor.
     * @throws UnsupportedException When objects of the receiver's class cannot be modelled.
     */
    public function instanceMethod(TypeInterface $receiver, string $name, ?string $from = null): ?Stmt\ClassMethod
    {
        $enum = EnumType::of($receiver);
        $class = $enum === null ? ObjectType::of($receiver)?->model() : null;
        $own = $class !== null && $from !== null && in_array($from, $this->hierarchy->ancestors($class->key), true) ? $this->declarations[$from]?->getMethod($name) : null;
        $method = match (true) {
            $own?->isPrivate() === true => $own,
            $class !== null => $this->declaredMethod($class, $name),
            $enum !== null => $this->enums->declaration($enum->model->key)?->getMethod($name),
            default => null,
        };

        return $method === null || $method->isStatic() || SignatureReader::isConstructor($method) ? null : $method;
    }

    /**
     * Finds the method a class has under a name, unless a trait or an unknown parent may provide another one.
     *
     * @param ClassModelData $class Class.
     * @param string $name Method name in any case.
     * @return Stmt\ClassMethod|null Method it declares or inherits, or null when that is not certain.
     */
    private function declaredMethod(ClassModelData $class, string $name): ?Stmt\ClassMethod
    {
        foreach ($class->lineage() as $ancestor) {
            $method = $ancestor->methods[strtolower($name)] ?? null;
            if ($method !== null) {
                return $method->isPrivate() && $ancestor !== $class ? null : $method;
            }
            if ($ancestor->declaration->getTraitUses() !== []) {
                return null;
            }
        }

        return null;
    }

    /**
     * Lists the methods that a call may invoke instead of the one it names, because the receiver is of a subclass.
     *
     * @param TypeInterface $receiver Type of the receiver, looking through a nullable type.
     * @param Stmt\ClassMethod $method Method the call names, as instanceMethod() found it.
     * @return list<Stmt\ClassMethod> Methods of known subclasses that override it.
     * @throws UnsupportedException When others may override it.
     */
    public function overriding(TypeInterface $receiver, Stmt\ClassMethod $method): array
    {
        $class = ObjectType::of($receiver)?->key;
        if ($class === null || $method->isPrivate() || $method->isFinal()) {
            return [];
        }
        $name = $method->name->toString();
        $unseen = $this->hierarchy->unseenOverride($class, $name);
        if ($unseen !== null) {
            throw new UnsupportedException("Unsupported call to {$name}(): a subclass of {$this->className($this->declarations[$class] ?? throw new \LogicException('Undeclared class.'))} may override it. The class is not final, and {$unseen}.");
        }
        $overriding = [];
        foreach ($this->hierarchy->descendants($class) as $descendant) {
            $declaration = $this->declarations[$descendant] ?? throw new \LogicException('Undeclared class.');
            $own = $declaration->getMethod($name);
            if ($own === null && $declaration->getTraitUses() !== []) {
                throw new UnsupportedException("Unsupported call to {$name}(): a trait of the subclass {$this->className($declaration)} may override it.");
            }
            $overriding = $own === null || $own->isAbstract() ? $overriding : [...$overriding, $own];
        }

        return $overriding;
    }

    /**
     * Lists the models of every class whose objects can be modelled.
     *
     * @return list<ClassModelData> Supported classes in declaration order.
     */
    public function supportedModels(): array
    {
        return array_values(array_filter(array_map($this->supportedModel(...), array_keys($this->declarations))));
    }

    /**
     * Returns the class declaring a method.
     *
     * @param Stmt\ClassMethod $method Method declaration.
     * @return string|null Lower-case fully qualified class name, or null when no indexed class declares it.
     */
    private function classDeclaring(Stmt\ClassMethod $method): ?string
    {
        $class = $this->classOfMethod[spl_object_id($method)] ?? null;

        return $class === null || $this->declarations[$class] === null ? null : $class;
    }

    /**
     * Returns the model of a class when its objects can be modelled.
     *
     * @param string $key Lower-case fully qualified class name.
     * @return ClassModelData|null Model, or null for undeclared or unsupported classes.
     */
    private function supportedModel(string $key): ?ClassModelData
    {
        try {
            return array_key_exists($key, $this->declarations) ? $this->model($key) : null;
        } catch (UnsupportedException) {
            return null;
        }
    }

    /**
     * Explains why a class declaration alone does not tell what happens when properties of its objects are used.
     *
     * Override to admit or reject further class features.
     *
     * @param Stmt\Class_ $declaration Class declaration.
     * @return string|null Reason, or null when the declaration is supported.
     */
    protected function unsupportedDeclaration(Stmt\Class_ $declaration): ?string
    {
        $magic = array_values(array_filter(
            $declaration->getMethods(),
            fn (Stmt\ClassMethod $method): bool => in_array($method->name->toLowerString(), $this->accessorMethods(), true),
        ));

        return match (true) {
            $declaration->getTraitUses() !== [] => 'traits are not supported',
            $magic !== [] => "magic method {$magic[0]->name->toString()} is not supported",
            $this->declaresHooks($declaration) => 'property hooks are not supported',
            default => null,
        };
    }

    /**
     * Tells whether reading or writing a property of a class can run a hook, wherever the property is declared.
     *
     * @param Stmt\Class_ $declaration Class declaration.
     * @return bool True when an ordinary property or one promoted by the constructor declares a hook.
     */
    private function declaresHooks(Stmt\Class_ $declaration): bool
    {
        $declarations = [...$declaration->getProperties(), ...($declaration->getMethod('__construct')?->params ?? [])];

        return array_filter($declarations, static fn (Stmt\Property|Node\Param $property): bool => $property->hooks !== []) !== [];
    }

    /**
     * Lists the magic methods that PHP may call where code uses a property.
     *
     * @return list<string> Lower-case method names.
     */
    protected function accessorMethods(): array
    {
        return ['__get', '__set', '__isset', '__unset'];
    }

    /**
     * Builds the model of a declared class.
     *
     * @param string $key Lower-case fully qualified class name.
     * @return ClassModelData|UnsupportedException Model, or why the class cannot be modelled.
     */
    private function build(string $key): ClassModelData|UnsupportedException
    {
        try {
            $type = $this->receiverType($key);
            $declaration = $this->declarations[$key] ?? throw new \LogicException('Missing declaration.');
            $methods = [];
            foreach ($declaration->getMethods() as $method) {
                $methods[$method->name->toLowerString()] = $method;
            }
            $ancestors = $this->hierarchy->ancestors($key);
            $parent = $ancestors === [] || in_array($key, $this->hierarchy->ancestors($ancestors[0]), true) ? null : $this->model($ancestors[0]);

            [$properties, $unavailable] = $this->properties($key, $declaration, $parent);
            $invariants = $this->contracts?->invariants($declaration) ?? [];
            $transitions = $this->contracts?->transitions($declaration) ?? [];
            $this->assertRulesApply([...$invariants, ...array_values($transitions)], $declaration, $unavailable);
            // The methods of a parent keep only the rules it declares, so a rule may not read what they can change.
            $own = array_filter($properties, static fn (PropertyModelData $property): bool => $property->owner === $key || $property->readonly);
            array_map(fn (Node\Expr $invariant) => $this->assertInvariantSupported($invariant, $own), $invariants);
            array_map(fn (Node\Expr $transition) => $this->assertTransitionSupported($transition, $own), $transitions);
            $ids = $this->hierarchy->unseenAccess($key) === null ? array_map(fn (string $class): int => $this->ids[$class], [$key, ...$this->hierarchy->descendants($key)]) : null;

            return new ClassModelData($key, $type->className, $this->ids[$key], $declaration, $properties, $methods, $invariants, $transitions, $parent, $ids, $unavailable);
        } catch (UnsupportedException $exception) {
            return $exception;
        }
    }

    /**
     * Requires the analysis to know all code that may change what the invariants and transitions of a class read.
     *
     * @param list<Node\Expr> $rules Invariants and transitions.
     * @param Stmt\Class_ $declaration Class declaring them.
     * @param array<string, string> $unavailable Why properties of the class cannot be modelled, by name.
     * @throws UnsupportedException When a trait may change the properties or one of them cannot be modelled.
     */
    private function assertRulesApply(array $rules, Stmt\Class_ $declaration, array $unavailable): void
    {
        if ($rules !== [] && $declaration->getTraitUses() !== []) {
            throw new UnsupportedException("Unsupported invariant or transition of {$this->className($declaration)}: the class uses traits, whose methods are not verified.");
        }
        foreach ((new NodeFinder())->findInstanceOf($rules, Node\Expr\PropertyFetch::class) as $fetch) {
            $reason = $fetch->name instanceof Node\Identifier ? $unavailable[$fetch->name->toString()] ?? null : null;
            if ($reason !== null) {
                throw new UnsupportedException($reason);
            }
        }
    }

    /**
     * Requires an invariant to read only `$this` and only properties no outside code changes and that hold no
     * objects, so that only the object's own methods can break it. Constants of an enum case it holds may be read.
     *
     * @param Node\Expr $invariant Invariant expression.
     * @param array<string, PropertyModelData> $properties Properties of the class.
     * @throws UnsupportedException For other variables, properties, calls of user code or `old()`.
     */
    protected function assertInvariantSupported(Node\Expr $invariant, array $properties): void
    {
        if ($this->oldReads($invariant) !== [] || !$this->readsOwnState($invariant, $properties)) {
            throw new UnsupportedException('Unsupported invariant: it may read only private, protected or readonly properties of $this that hold no objects.');
        }
    }

    /**
     * Requires a transition to relate the entry state to the resulting one, reading only what an invariant may read,
     * so that only the object's own methods can break it.
     *
     * @param Node\Expr $transition Transition expression.
     * @param array<string, PropertyModelData> $properties Properties of the class.
     * @throws UnsupportedException For other variables, properties or calls of user code, or when only one state is read.
     */
    protected function assertTransitionSupported(Node\Expr $transition, array $properties): void
    {
        if (!$this->readsOwnState($transition, $properties)) {
            throw new UnsupportedException('Unsupported transition: it may read only private, protected or readonly properties of $this that hold no objects.');
        }

        $isFetch = static fn (Node $node): bool => $node instanceof Node\Expr\PropertyFetch;
        $finder = new NodeFinder();
        $previous = $finder->find($this->oldReads($transition), $isFetch);
        $resulting = array_filter($finder->find([$transition], $isFetch), static fn (Node $fetch): bool => !in_array($fetch, $previous, true));
        if ($previous === [] || $resulting === []) {
            throw new UnsupportedException('Unsupported transition: it must relate \PHPVerify\old() of a property to the resulting state of a property.');
        }
    }

    /**
     * Lists the calls of `old()` in a contract expression.
     *
     * @param Node\Expr $expression Contract expression.
     * @return list<Node> Calls reading the entry state.
     */
    private function oldReads(Node\Expr $expression): array
    {
        return (new NodeFinder())->find([$expression], static fn (Node $node): bool => $node instanceof Node\Expr\FuncCall && $node->name instanceof Name && $node->name->toLowerString() === 'phpverify\\old');
    }

    /**
     * Tells whether an expression reads only `$this` and only properties no outside code changes and that hold no
     * objects. Constants of an enum case such a property holds may be read.
     *
     * @param Node\Expr $expression Contract expression.
     * @param array<string, PropertyModelData> $properties Properties of the class.
     * @return bool False when it reads other variables or properties, or calls user code.
     */
    private function readsOwnState(Node\Expr $expression, array $properties): bool
    {
        $finder = new NodeFinder();
        $variables = $finder->find([$expression], static fn (Node $node): bool => $node instanceof Node\Expr\Variable && $node->name !== 'this');
        $calls = $finder->find([$expression], static fn (Node $node): bool => $node instanceof Node\Expr\CallLike && !$node instanceof Node\Expr\FuncCall);
        $fetches = $finder->find([$expression], static fn (Node $node): bool => $node instanceof Node\Expr\PropertyFetch || $node instanceof Node\Expr\NullsafePropertyFetch);
        $own = static fn (Node $fetch): ?PropertyModelData => $fetch instanceof Node\Expr\PropertyFetch && $fetch->var instanceof Node\Expr\Variable && $fetch->var->name === 'this' && $fetch->name instanceof Node\Identifier
            ? $properties[$fetch->name->toString()] ?? null
            : null;
        $unsupported = array_filter($fetches, static function (Node $fetch) use ($own): bool {
            $holder = $fetch instanceof Node\Expr\PropertyFetch ? $own($fetch->var) : null;
            if ($holder !== null && EnumType::of($holder->type) !== null) {
                return false;
            }
            $property = $own($fetch);

            return $property === null || $property->externallyMutable || ObjectType::of($property->type) !== null;
        });

        return $variables === [] && $calls === [] && $unsupported === [];
    }

    /**
     * Collects the instance properties the code of a class can name.
     *
     * Where code the analysis does not model may be involved, only private properties of the class itself are certain to
     * behave as declared: no subclass, parent or trait can hook, redeclare or access them, and accessor methods run
     * only for properties the class has unset.
     *
     * @param string $key Lower-case fully qualified class name.
     * @param Stmt\Class_ $declaration Class declaration.
     * @param ClassModelData|null $parent Model of the class it extends.
     * @return array{array<string, PropertyModelData>, array<string, string>} Properties by name, and why others cannot be modelled.
     */
    private function properties(string $key, Stmt\Class_ $declaration, ?ClassModelData $parent): array
    {
        [$declared, $unavailable] = $this->declaredProperties($key, $declaration);
        $hidden = $this->hiddenBehaviour($key);
        $unset = $hidden === null ? [] : $this->unsetProperties($key, $declaration);
        $inherited = array_filter($parent->properties ?? [], static fn (PropertyModelData $property): bool => $property->visibility !== VisibilityEnum::Private);
        $properties = $hidden === null ? $inherited : [];
        foreach ($declared as $name => $property) {
            if ($property->readonly && isset($parent?->property($name)->owner) && $parent->property($name)->visibility !== VisibilityEnum::Private) {
                throw new UnsupportedException("Unsupported readonly property {$this->className($declaration)}::\${$name}: its parent declares it too, and PHP lets only one of the classes initialize it.");
            }
            if ($hidden !== null && ($property->visibility !== VisibilityEnum::Private || isset($unset[$name]) || isset($unset['']) || $this->isHooked($declaration, $name))) {
                $unavailable[$name] = "Unsupported access to {$this->className($declaration)}::\${$name}: {$hidden}.";
            } elseif (isset($inherited[$name]) && (!$inherited[$name]->type->equals($property->type) || $inherited[$name]->refinement('value') !== $property->refinement('value'))) {
                $unavailable[$name] = "Unsupported property {$this->className($declaration)}::\${$name}: its parent declares it with another PHPDoc type.";
            } else {
                $properties[$name] = isset($inherited[$name]) ? $property->redeclaring($inherited[$name]) : $property;
            }
        }
        foreach ($hidden === null ? [] : $inherited as $name => $property) {
            $unavailable[$name] ??= "Unsupported access to {$this->className($declaration)}::\${$name}: {$hidden}.";
        }
        $unavailable += array_diff_key($parent->unavailable ?? [], $properties);

        return [array_diff_key($properties, $unavailable), $unavailable];
    }

    /**
     * Collects the instance properties a class declares, including promoted constructor parameters.
     *
     * Static properties are not object state and are not modelled.
     *
     * @param string $key Lower-case fully qualified class name.
     * @param Stmt\Class_ $declaration Class declaration.
     * @return array{array<string, PropertyModelData>, array<string, string>} Properties by name, and why others are not supported.
     */
    private function declaredProperties(string $key, Stmt\Class_ $declaration): array
    {
        $properties = $unsupported = [];
        $add = function (string $name, ?Node $type, Stmt\Property|Node\Param $modifiers, ?Node\Expr $default, bool $promoted) use (&$properties, &$unsupported, $key, $declaration): void {
            try {
                $properties[$name] = $this->property($key, $declaration, $name, $type, $modifiers->getDocComment()?->getText(), $modifiers, $default, $promoted);
            } catch (UnsupportedException $exception) {
                $unsupported[$name] = $exception->getMessage();
            }
        };
        foreach ($declaration->getProperties() as $group) {
            foreach ($group->isStatic() ? [] : $group->props as $item) {
                $add($item->name->toString(), $group->type, $group, $item->default, false);
            }
        }
        foreach ($declaration->getMethod('__construct')?->params ?? [] as $parameter) {
            if ($parameter->isPromoted() && $parameter->var instanceof Node\Expr\Variable && is_string($parameter->var->name)) {
                $add($parameter->var->name, $parameter->type, $parameter, null, true);
            }
        }

        return [$properties, $unsupported];
    }

    /**
     * Lists the properties the code of a class, its traits included, unsets.
     *
     * @param string $key Lower-case fully qualified class name.
     * @param Stmt\Class_ $declaration Class declaration.
     * @return array<string, true> Property names; the empty one when others may be unset too.
     */
    private function unsetProperties(string $key, Stmt\Class_ $declaration): array
    {
        $finder = new NodeFinder();
        $traits = $this->hierarchy->traits($key);
        $names = $traits === null ? ['' => true] : [];
        foreach ($finder->findInstanceOf([$declaration, ...$traits ?? []], Stmt\Unset_::class) as $unset) {
            foreach ($finder->findInstanceOf($unset->vars, Node\Expr\PropertyFetch::class) as $fetch) {
                $names[$fetch->name instanceof Node\Identifier ? $fetch->name->toString() : ''] = true;
            }
        }

        return $names;
    }

    /**
     * Tells whether a class declares hooks for a property.
     *
     * @param Stmt\Class_ $declaration Class declaration.
     * @param string $name Property name.
     * @return bool True when reading or writing it may run a hook.
     */
    private function isHooked(Stmt\Class_ $declaration, string $name): bool
    {
        foreach ($declaration->getProperties() as $group) {
            foreach ($group->hooks === [] ? [] : $group->props as $item) {
                if ($item->name->toString() === $name) {
                    return true;
                }
            }
        }
        $promoted = array_filter($declaration->getMethod('__construct')?->params ?? [], static fn (Node\Param $parameter): bool => $parameter->hooks !== [] && $parameter->var instanceof Node\Expr\Variable && $parameter->var->name === $name);

        return $promoted !== [];
    }

    /**
     * Builds the model of one property.
     *
     * @param string $key Lower-case fully qualified name of the declaring class.
     * @param Stmt\Class_ $declaration Declaring class.
     * @param string $name Property name.
     * @param Node|null $type Declared type.
     * @param string|null $doc Doc comment refining the type.
     * @param Stmt\Property|Node\Param $modifiers Declaration carrying the visibilities and `readonly`.
     * @param Node\Expr|null $default Default value; a property without a type and a default starts as null.
     * @param bool $promoted Whether a constructor parameter declares it.
     * @return PropertyModelData Property model.
     * @throws UnsupportedException For unsupported types or a set visibility PHP rejects.
     */
    private function property(string $key, Stmt\Class_ $declaration, string $name, ?Node $type, ?string $doc, Stmt\Property|Node\Param $modifiers, ?Node\Expr $default, bool $promoted): PropertyModelData
    {
        $readonly = $modifiers->isReadonly() || $declaration->isReadonly();
        $visibility = VisibilityEnum::of($modifiers);
        $setVisibility = VisibilityEnum::ofWrites($modifiers, $readonly);
        if ($setVisibility->isWiderThan($visibility)) {
            throw new UnsupportedException("Unsupported property {$this->className($declaration)}::\${$name}: its visibility must not be weaker than its set visibility.");
        }

        $declared = $this->types->declared($type, $this->documentation->variables($doc)[$name] ?? $this->documentation->varType($doc));

        return new PropertyModelData(
            $name,
            $key,
            $this->ids[$key],
            $declared->type,
            $declared->refinements,
            $visibility,
            $setVisibility,
            $readonly,
            $default ?? ($type === null && !$promoted ? new Node\Expr\ConstFetch(new Node\Name('null')) : null),
            $promoted,
        );
    }

    /**
     * Returns the fully qualified name of a class as declared.
     *
     * @param Stmt\Class_ $declaration Class declaration.
     * @return string Name.
     */
    private function className(Stmt\Class_ $declaration): string
    {
        return $declaration->namespacedName?->toString() ?? $declaration->name?->toString() ?? 'class@anonymous';
    }

    /**
     * Indexes the classes declared at top level or in namespaces; a name declared twice is ambiguous.
     *
     * @param Node $node Top-level node.
     */
    private function index(Node $node): void
    {
        match (true) {
            $node instanceof Stmt\Namespace_ => array_map($this->index(...), $node->stmts),
            $node instanceof Stmt\Class_ && $node->namespacedName !== null => $this->add($node->namespacedName->toLowerString(), $node),
            $node instanceof Stmt\Interface_ && $node->namespacedName !== null => $this->addInterface($node->namespacedName->toLowerString(), $node),
            default => null,
        };
    }

    /**
     * Records an interface declaration; one declared more than once is ambiguous.
     *
     * @param string $key Lower-case fully qualified interface name.
     * @param Stmt\Interface_ $declaration Interface declaration.
     */
    private function addInterface(string $key, Stmt\Interface_ $declaration): void
    {
        $this->interfaces[$key] = array_key_exists($key, $this->interfaces) ? null : $declaration;
    }

    /**
     * Lists the methods declared in the source that a method implements or overrides: those of the interfaces its class
     * or enum implements, of the interfaces they extend, and of the classes its class extends.
     *
     * @param Stmt\ClassMethod $method Method of a class or enum.
     * @return list<Stmt\ClassMethod> Methods of the same name whose contracts it must honour.
     * @throws UnsupportedException When an interface is declared more than once, so that its contracts are not certain.
     */
    public function implemented(Stmt\ClassMethod $method): array
    {
        $class = $this->classDeclaring($method);
        $ancestors = $class === null || $method->isPrivate() || $method->isStatic() || SignatureReader::isConstructor($method) ? [] : $this->hierarchy->ancestors($class);
        $declarations = [...$this->interfacesOf($method), ...array_map(fn (string $ancestor): ?Stmt\Class_ => $this->declarations[$ancestor], $ancestors)];
        $implemented = array_map(static fn (?Stmt\ClassLike $declaration): ?Stmt\ClassMethod => $declaration?->getMethod($method->name->toString()), $declarations);

        return array_values(array_filter($implemented, static fn (?Stmt\ClassMethod $implemented): bool => $implemented?->isPrivate() === false));
    }

    /**
     * Tells whether the class of a method, or one it extends, declares transitions, whether or not its objects can be modelled.
     *
     * @param Stmt\ClassMethod $method Method declaration.
     * @return bool True when they restrict the class's methods.
     */
    public function declaresTransitions(Stmt\ClassMethod $method): bool
    {
        $class = $this->classDeclaring($method);

        foreach ($class === null ? [] : [$class, ...$this->hierarchy->ancestors($class)] as $declaring) {
            if ($this->declarations[$declaring] !== null && $this->contracts?->hasTransitions($this->declarations[$declaring]) === true) {
                return true;
            }
        }

        return false;
    }

    /**
     * Requires every transition declared for a method to be one its class declares, since those of an enum, whose cases
     * have no changing state, or of an implemented interface would not be checked.
     *
     * @param Stmt\ClassMethod $method Method of a class or enum.
     * @throws UnsupportedException When its enum or an interface it implements declares transitions.
     */
    public function assertTransitionsChecked(Stmt\ClassMethod $method): void
    {
        $unchecked = array_filter([$this->enums->declarationOf($method), ...$this->interfacesOf($method)], fn (?Stmt\ClassLike $declaration): bool => $declaration !== null && $this->contracts?->hasTransitions($declaration) === true);
        if ($unchecked !== []) {
            throw new UnsupportedException('Unsupported transition on ' . (current($unchecked)->namespacedName?->toString() ?? 'an interface') . ': declare it on the class whose objects it restricts.');
        }
    }

    /**
     * Lists the interfaces declared in the source that the class or enum of a method implements, directly or through
     * the interfaces they extend.
     *
     * @param Stmt\ClassMethod $method Method of a class or enum.
     * @return list<Stmt\Interface_> Distinct interfaces.
     * @throws UnsupportedException When an interface is declared more than once, so that its contracts are not certain.
     */
    private function interfacesOf(Stmt\ClassMethod $method): array
    {
        $class = $this->classDeclaring($method);
        $declaration = $class === null ? $this->enums->declarationOf($method) : $this->declarations[$class];
        $declarations = [$declaration, ...array_map(fn (string $ancestor): ?Stmt\Class_ => $this->declarations[$ancestor], $class === null ? [] : $this->hierarchy->ancestors($class))];
        $pending = array_map(static fn (Name $name): string => $name->toLowerString(), array_merge(...array_map(static fn (?Stmt\ClassLike $declaring): array => $declaring->implements ?? [], $declarations)));
        $seen = [];
        $interfaces = [];
        while ($pending !== []) {
            $key = array_pop($pending);
            if (isset($seen[$key]) || !array_key_exists($key, $this->interfaces)) {
                continue;
            }
            $interface = $this->interfaces[$key] ?? throw new UnsupportedException("Unsupported implementation: interface {$key} is declared more than once.");
            $seen[$key] = true;
            $interfaces[] = $interface;
            $pending = [...$pending, ...array_map(static fn (Name $name): string => $name->toLowerString(), $interface->extends)];
        }

        return $interfaces;
    }

    /**
     * Records a class declaration.
     *
     * @param string $key Lower-case fully qualified class name.
     * @param Stmt\Class_ $declaration Class declaration.
     */
    private function add(string $key, Stmt\Class_ $declaration): void
    {
        $this->declarations[$key] = array_key_exists($key, $this->declarations) ? null : $declaration;
        $this->ids[$key] ??= count($this->ids) + 1;
        foreach ($declaration->getMethods() as $method) {
            $this->classOfMethod[spl_object_id($method)] = $key;
            $this->classesByMethod[$method->name->toLowerString()][$key] = true;
        }
    }
}
