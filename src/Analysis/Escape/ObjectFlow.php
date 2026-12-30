<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Escape;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PHPVerify\Analysis\Escape\Data\CodeUnitData;
use PHPVerify\Analysis\Escape\Data\MemberData;

/**
 * Follows the objects of one class through a source by the types the code declares.
 *
 * An object is *kept* while it is only where a declared type names its class: in parameters, results and properties of
 * such a type, and in local variables of functions. Whatever else happens to an expression that may be one lets it
 * escape: it can then be in a value whose type tells nothing about it. Because of this, an expression whose type does
 * not name the class holds no kept object, and only the others need to be followed.
 *
 * A variadic parameter is the one place whose type names the class of its elements. So a value is followed in two roles:
 * it may *hold* an object, by being one, or *contain* objects, as an array of them. Such an array is kept only in local
 * variables; what is read from it holds an object again.
 */
final class ObjectFlow
{
    /** Functions reading local variables by name. */
    private const array READING_VARIABLES = ['compact', 'extract', 'get_defined_vars', 'func_get_args', 'func_get_arg', 'parse_str'];

    /** Methods PHP calls where the code shows no call. */
    private const array IMPLICIT_METHODS = ['__get', '__call', '__callstatic', '__invoke', 'offsetget', 'current', 'key', 'getiterator'];

    /** @var array<string, true> Properties whose type names the class, by name; an empty name if there are any. */
    private readonly array $properties;

    /** @var array<string, true> Functions and methods whose result type does, by lower-case name; an empty name if there are any. */
    private readonly array $returning;

    /** Whether a function, which may be called by a computed name, returns an object. */
    private readonly bool $isMade;

    /** @var array<string, true> Variables of the current unit that may hold an object. */
    private array $variables = [];

    /** @var array<string, true> Variables of the current unit that may contain objects. */
    private array $arrays = [];

    /** @var array<string, true> Variables of the current unit that other code may share. */
    private array $shared = [];

    private bool $isFunction = true;

    private bool $hasNested = false;

    /** @var array<string, string|null> Classes of the parameters of the current unit that only receive calls, by name; null where they are not certain. */
    private array $declared = [];

    /** Whether the source gives the name of an exception away, so that code may create one by a computed name. */
    private readonly bool $isNamed;

    /**
     * @param SourceCode $source Analysed source.
     * @param ClassFamily $family Names of the class.
     * @param ExceptionUse|null $exceptions Tells what code does with exceptions, when the objects are these.
     */
    public function __construct(private readonly SourceCode $source, private readonly ClassFamily $family, private readonly ?ExceptionUse $exceptions = null)
    {
        $named = fn (array $members): array => array_map(static fn (array $some): bool => true, array_filter($members, fn (array $some): bool => array_filter($some, fn (MemberData $member): bool => $family->isNamedBy($member->type, $member->class)) !== []));
        $properties = $named($source->properties());
        $returning = $named($source->methods());
        $functions = array_keys($named($source->functions()));
        $this->isMade = $functions !== [];
        foreach ($functions as $function) {
            $returning[substr((string) strrchr("\\{$function}", '\\'), 1)] = true;
        }
        $this->properties = $properties === [] ? [] : [...$properties, '' => true];
        $this->returning = $returning === [] ? [] : [...$returning, '' => true];
        $this->isNamed = $exceptions !== null && $this->givesName();
    }

    /**
     * Finds where an object of the class may escape.
     *
     * @return Node|null First such place, or null when all objects the source has are kept.
     */
    public function escape(): ?Node
    {
        foreach (self::IMPLICIT_METHODS as $method) {
            foreach (isset($this->returning[$method]) ? $this->source->methods()[$method] ?? [] : [] as $member) {
                if ($this->family->isNamedBy($member->type, $member->class)) {
                    return $member->type;
                }
            }
        }
        foreach ($this->source->strings() as $text => $string) {
            $member = substr((string) strrchr(":{$text}", ':'), 1);
            if (($this->exceptions === null && $this->family->isNamedIn((string) $text)) || ($member !== '' && isset($this->returning[$member]))) {
                return $string;
            }
        }
        foreach ($this->isMade && $this->source->callsComputed() ? $this->source->functions() : [] as $functions) {
            foreach ($functions as $function) {
                if ($this->family->isNamedBy($function->type, '')) {
                    return $function->type;
                }
            }
        }
        $accessed = [...array_change_key_case($this->properties), ...$this->returning];
        foreach ($this->source->units() as $unit) {
            if ($this->isNamed || isset($unit->names['set_exception_handler']) || $this->family->runs($unit->class) || $this->family->isMentioned($unit->names) || array_intersect_key($unit->members, $accessed) !== []) {
                $escape = $this->escapeFrom($unit);
                if ($escape !== null) {
                    return $escape;
                }
            }
        }

        return null;
    }

    /**
     * Finds the first escape in a unit.
     *
     * @param CodeUnitData $unit Unit.
     * @return Node|null Place, or null.
     */
    private function escapeFrom(CodeUnitData $unit): ?Node
    {
        $finder = new NodeFinder();
        $nodes = $unit->nodes();
        $this->isFunction = $unit->isFunction;
        $this->hasNested = $finder->findFirst($nodes, static fn (Node $node): bool => $node instanceof Stmt\ClassLike) !== null;
        $this->variables = $this->arrays = $this->shared = $this->declared = [];
        $writes = [];
        foreach ($finder->findInstanceOf($nodes, Node::class) as $node) {
            $this->share($node);
            match (true) {
                $node instanceof Node\Param && $node->var instanceof Expr\Variable => $this->declareParameter($node, $unit->class),
                $node instanceof Stmt\Catch_ && $node->var !== null => $this->declare($node->var, array_filter($node->types, fn (Node\Name $type): bool => $this->family->isNamedBy($type, $unit->class)) !== []),
                $node instanceof Expr\Assign && $node->var instanceof Expr\Variable, $node instanceof Expr\AssignRef && $node->var instanceof Expr\Variable, $node instanceof Expr\AssignOp\Coalesce && $node->var instanceof Expr\Variable => $writes[] = [$node->var, $node->expr],
                $node instanceof Node\StaticVar && $node->default !== null => $writes[] = [$node->var, $node->default],
                $node instanceof Stmt\Foreach_ => $writes[] = [$node->valueVar, new Expr\ArrayDimFetch($node->expr)],
                default => null,
            };
        }
        $this->declared = $this->exceptions === null ? [] : $this->receivers($nodes, $unit->class);
        do {
            $known = count($this->variables) + count($this->arrays);
            foreach ($writes as [$variable, $value]) {
                $this->declare($variable, $this->mayHold($value, $unit->class));
                $this->arrays += $variable instanceof Expr\Variable && is_string($variable->name) && $this->mayContain($value) ? [$variable->name => true] : [];
            }
        } while (count($this->variables) + count($this->arrays) > $known);
        $hidden = $this->variables === [] && $this->arrays === [] && !($unit->isFunction && $this->family->runs($unit->class)) ? null : self::hiddenAccess($nodes);
        if ($hidden !== null) {
            return $hidden;
        }
        foreach ($nodes as $node) {
            $escape = $this->visit($node, [], $unit->class);
            if ($escape !== null) {
                return $escape;
            }
        }

        return null;
    }

    /**
     * Finds code that may use local variables without naming them.
     *
     * @param list<Node> $nodes Code.
     * @return Node|null First such node, or null.
     */
    public static function hiddenAccess(array $nodes): ?Node
    {
        return (new NodeFinder())->findFirst($nodes, static fn (Node $node): bool => ($node instanceof Expr\Variable && !is_string($node->name)) || $node instanceof Expr\Include_ || $node instanceof Expr\Eval_
            || ($node instanceof Expr\FuncCall && $node->name instanceof Node\Name && in_array(strtolower($node->name->getLast()), self::READING_VARIABLES, true)));
    }

    /**
     * Records a variable that may hold an object.
     *
     * @param Expr $variable Variable.
     * @param bool $mayHold Whether it may.
     */
    private function declare(Expr $variable, bool $mayHold): void
    {
        if ($mayHold && $variable instanceof Expr\Variable && is_string($variable->name)) {
            $this->variables[$variable->name] = true;
        }
    }

    /**
     * Finds the classes of the parameters whose value nothing replaces, since they only receive calls and accesses.
     *
     * @param list<Node> $nodes Code of the unit.
     * @param string $class Class-like whose code this is.
     * @return array<string, string|null> Lower-case class names by parameter; null for one that another parameter shares its name with.
     */
    private function receivers(array $nodes, string $class): array
    {
        $finder = new NodeFinder();
        $classes = $uses = [];
        foreach ($finder->findInstanceOf($nodes, Node::class) as $node) {
            if ($node instanceof Node\Param && $node->var instanceof Expr\Variable && is_string($node->var->name)) {
                $type = $node->type instanceof Node\NullableType ? $node->type->type : $node->type;
                $known = $type instanceof Node\Name && !$node->variadic && !$node->byRef ? $this->named($type, $class) : null;
                $classes[$node->var->name] = array_key_exists($node->var->name, $classes) && $classes[$node->var->name] !== $known ? null : $known;
            }
            $plain = match (true) {
                $node instanceof Expr\MethodCall, $node instanceof Expr\NullsafeMethodCall, $node instanceof Expr\PropertyFetch, $node instanceof Expr\NullsafePropertyFetch, $node instanceof Node\Param => $node->var,
                $node instanceof Node\ClosureUse && !$node->byRef => $node->var,
                default => null,
            };
            foreach (['+' => $node, '-' => $plain] as $sign => $variable) {
                if ($variable instanceof Expr\Variable && is_string($variable->name)) {
                    $uses[$variable->name] = ($uses[$variable->name] ?? 0) + ($sign === '+' ? 1 : -1);
                }
            }
        }

        return array_filter($classes, static fn (string|int $name): bool => ($uses[$name] ?? 0) === 0, ARRAY_FILTER_USE_KEY);
    }

    /**
     * Records a parameter that may hold an object, or contain objects if it is variadic.
     *
     * @param Node\Param $parameter Parameter.
     * @param string $class Class-like whose code this is.
     */
    private function declareParameter(Node\Param $parameter, string $class): void
    {
        $isNamed = $this->family->isNamedBy($parameter->type, $class) || $this->namesNested($parameter->type);
        if (!$parameter->variadic) {
            $this->declare($parameter->var, $isNamed);
        } elseif ($isNamed && $parameter->var instanceof Expr\Variable && is_string($parameter->var->name)) {
            $this->arrays[$parameter->var->name] = true;
        }
    }

    /**
     * Tells whether a type names the class by `self` or `static` in a class-like declared inside a function, whose name is not at hand.
     *
     * @param Node|null $type Declared type.
     * @return bool True when it may.
     */
    private function namesNested(?Node $type): bool
    {
        return $this->hasNested && (new NodeFinder())->findFirst($type === null ? [] : [$type], static fn (Node $node): bool => $node instanceof Node\Name && $node->isSpecialClassName()) !== null;
    }

    /**
     * Records variables that a reference or a `global` statement makes available elsewhere.
     *
     * @param Node $node Any node.
     */
    private function share(Node $node): void
    {
        $variables = match (true) {
            $node instanceof Expr\AssignRef => [$node->var, $node->expr],
            $node instanceof Stmt\Global_ => $node->vars,
            $node instanceof Stmt\Foreach_ && $node->byRef => [$node->valueVar],
            ($node instanceof Node\ArrayItem || $node instanceof Node\ClosureUse || $node instanceof Node\Param) && $node->byRef => [$node instanceof Node\ArrayItem ? $node->value : $node->var],
            default => [],
        };
        foreach ($variables as $variable) {
            if ($variable instanceof Expr\Variable && is_string($variable->name)) {
                $this->shared[$variable->name] = true;
            }
        }
    }

    /**
     * Looks for an escape in a node and everything in it.
     *
     * @param Node $node Node.
     * @param list<Node> $parents Nodes it is in, the closest first.
     * @param string $class Lower-case name of the class-like whose code this is.
     * @return Node|null Place, or null.
     */
    private function visit(Node $node, array $parents, string $class): ?Node
    {
        if ($node instanceof Expr && (($this->mayHold($node, $class) && !$this->isKept($node, $parents, $class)) || ($this->mayContain($node) && !$this->isArrayKept($node, $parents, $class)))) {
            return $node;
        }
        if ($this->givesAway($node, $parents, $class)) {
            return $node;
        }
        $inside = $node instanceof Stmt\ClassLike ? SourceCode::key($node) : $class;
        array_unshift($parents, $node);
        foreach ($node->getSubNodeNames() as $name) {
            $children = $node->{$name};
            foreach (is_array($children) ? $children : [$children] as $child) {
                $escape = $child instanceof Node ? $this->visit($child, $parents, $inside) : null;
                if ($escape !== null) {
                    return $escape;
                }
            }
        }

        return null;
    }

    /**
     * Tells whether code gives away something that is no object of the class but yields one: its name, or a callable returning one.
     *
     * @param Node $node Any node.
     * @param list<Node> $parents Nodes it is in.
     * @param string $class Class-like whose code this is.
     * @return bool True when it does.
     */
    private function givesAway(Node $node, array $parents, string $class): bool
    {
        if ($this->exceptions !== null && ($this->exceptions->isHandledUntyped($node, $class) || $this->mayAskForStack($node, $class))) {
            return true;
        }

        return match (true) {
            $this->exceptions !== null && ($node instanceof Expr\ClassConstFetch || $node instanceof Node\Scalar\MagicConst) => false,
            $node instanceof Expr\ClassConstFetch => $node->name instanceof Node\Identifier && $node->name->toLowerString() === 'class'
                && ($node->class instanceof Expr ? $this->mayHold($node->class, $class) : $this->family->creates($node->class, $class))
                && !($parents[0] ?? null) instanceof Expr\BinaryOp\Identical && !($parents[0] ?? null) instanceof Expr\BinaryOp\NotIdentical,
            $node instanceof Node\Scalar\MagicConst\Class_, $node instanceof Node\Scalar\MagicConst\Method => $this->family->runs($class),
            $node instanceof Node\PropertyHook => ($parents[0] ?? null) instanceof Stmt\Property || ($parents[0] ?? null) instanceof Node\Param ? $this->family->isNamedBy($parents[0]->type, $class) : true,
            $node instanceof Expr\CallLike && $node->isFirstClassCallable() => match (true) {
                $node instanceof Expr\FuncCall => $this->returning !== [] && (!$node->name instanceof Node\Name || isset($this->returning[strtolower($node->name->getLast())])),
                $node instanceof Expr\New_ => false,
                default => $this->mayReturn($node->name) || $this->exceptions?->yields($node) === true,
            },
            default => false,
        };
    }

    /**
     * Tells whether code calls a method of an exception by a computed name, which may be one returning its call stack or the previous exception.
     *
     * @param Node $node Any node.
     * @param string $class Class-like whose code this is.
     * @return bool True when it may.
     */
    private function mayAskForStack(Node $node, string $class): bool
    {
        $receiver = match (true) {
            $node instanceof Expr\MethodCall, $node instanceof Expr\NullsafeMethodCall => $node->var,
            $node instanceof Expr\StaticCall => $node->class,
            default => null,
        };

        return $receiver !== null && ComputedName::mayCall($node->name, [...TraceFlow::SOURCES, 'getprevious'])
            && ($receiver instanceof Expr ? $this->mayHold($receiver, $class) : $this->family->runs($class) && $this->family->isNamedBy($receiver, $class));
    }

    /**
     * Tells whether the source has the name of a class as a value.
     *
     * @return bool True for a string, for `Name::class` and where code that uses such objects asks for the class of any.
     */
    private function givesName(): bool
    {
        foreach (array_keys($this->source->strings()) as $text) {
            if (ClassFamily::isExceptionName((string) $text) || $this->family->isNamedIn((string) $text)) {
                return true;
            }
        }
        $gives = fn (Node $node): bool => match (true) {
            $node instanceof Expr\ClassConstFetch => $node->name instanceof Node\Identifier && $node->name->toLowerString() === 'class' && ($node->class instanceof Expr || $node->class->isSpecialClassName() || $this->family->creates($node->class, '')),
            $node instanceof Expr\FuncCall => $node->name instanceof Node\Name && in_array(strtolower($node->name->getLast()), ['get_class', 'get_called_class', 'get_parent_class', 'get_debug_type'], true),
            default => $node instanceof Node\Scalar\MagicConst\Class_,
        };
        foreach ($this->source->units() as $unit) {
            if (($this->family->isMentioned($unit->names) || $this->family->runs($unit->class)) && (new NodeFinder())->findFirst($unit->nodes(), $gives) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Tells whether the value of an expression may be a kept object.
     *
     * @param Expr $value Expression.
     * @param string $class Class-like whose code this is.
     * @return bool True unless its type shows that it is not.
     */
    private function mayHold(Expr $value, string $class): bool
    {
        $yielded = self::yielded($value);
        if ($yielded !== []) {
            return array_filter($yielded, fn (Expr $result): bool => $this->mayHold($result, $class)) !== [];
        }
        if ($this->isNamed && $this->exceptions?->creates($value) === true) {
            return true;
        }

        return match (true) {
            $value instanceof Expr\Variable => $value->name === 'this' ? $this->family->runs($class) : is_string($value->name) && isset($this->variables[$value->name]),
            $value instanceof Expr\PropertyFetch, $value instanceof Expr\NullsafePropertyFetch, $value instanceof Expr\StaticPropertyFetch => isset($this->properties[$value->name instanceof Node\Identifier ? $value->name->toString() : '']) || $this->isForeign($value, $class),
            $value instanceof Expr\CallLike && $value->isFirstClassCallable() => false,
            $value instanceof Expr\MethodCall, $value instanceof Expr\NullsafeMethodCall, $value instanceof Expr\StaticCall => $this->mayReturn($value->name) || $this->isForeign($value, $class),
            $value instanceof Expr\FuncCall => $value->name instanceof Node\Name && isset($this->returning[strtolower($value->name->getLast())]),
            $value instanceof Expr\New_ => match (true) {
                $value->class instanceof Node\Name => $this->family->creates($value->class, $class),
                $value->class instanceof Stmt\Class_ => $value->class->extends !== null && $this->family->creates($value->class->extends, $class),
                default => $this->mayHold($value->class, $class),
            },
            $value instanceof Expr\Clone_, $value instanceof Expr\Cast\Object_ => $this->mayHold($value->expr, $class),
            $value instanceof Expr\ArrayDimFetch => $this->mayContain($value->var),
            $value instanceof Node\Scalar, $value instanceof Expr\BinaryOp, $value instanceof Expr\AssignOp, $value instanceof Expr\Cast,
            $value instanceof Expr\PreInc, $value instanceof Expr\PreDec, $value instanceof Expr\PostInc, $value instanceof Expr\PostDec,
            $value instanceof Expr\UnaryMinus, $value instanceof Expr\UnaryPlus, $value instanceof Expr\BitwiseNot, $value instanceof Expr\BooleanNot,
            $value instanceof Expr\ConstFetch, $value instanceof Expr\ClassConstFetch, $value instanceof Expr\Array_, $value instanceof Expr\List_,
            $value instanceof Expr\Closure, $value instanceof Expr\ArrowFunction, $value instanceof Expr\Isset_, $value instanceof Expr\Empty_, $value instanceof Expr\Instanceof_,
            $value instanceof Expr\Print_, $value instanceof Expr\Exit_, $value instanceof Expr\Include_, $value instanceof Expr\Eval_, $value instanceof Expr\Throw_,
            $value instanceof Expr\Yield_, $value instanceof Expr\YieldFrom, $value instanceof Expr\ShellExec => false,
            default => true,
        };
    }

    /**
     * Tells whether the value of an expression may be an array of kept objects.
     *
     * @param Expr $value Expression.
     * @return bool True for a variadic parameter whose type names the class, and what is made of it without letting an object escape.
     */
    private function mayContain(Expr $value): bool
    {
        return match (true) {
            $value instanceof Expr\Variable => is_string($value->name) && isset($this->arrays[$value->name]),
            $value instanceof Expr\BinaryOp\Plus => $this->mayContain($value->left) || $this->mayContain($value->right),
            default => array_filter(self::yielded($value), $this->mayContain(...)) !== [],
        };
    }

    /**
     * Lists the expressions in an expression of which one yields its value unchanged.
     *
     * @param Expr $value Expression.
     * @return list<Expr> Expressions; none where it makes its value itself.
     */
    public static function yielded(Expr $value): array
    {
        return match (true) {
            $value instanceof Expr\Assign, $value instanceof Expr\AssignRef, $value instanceof Expr\ErrorSuppress => [$value->expr],
            $value instanceof Expr\AssignOp\Coalesce => [$value->var, $value->expr],
            $value instanceof Expr\BinaryOp\Coalesce => [$value->left, $value->right],
            $value instanceof Expr\Ternary => [$value->if ?? $value->cond, $value->else],
            $value instanceof Expr\Match_ => array_values(array_map(static fn (Node\MatchArm $arm): Expr => $arm->body, $value->arms)),
            default => [],
        };
    }

    /**
     * Tells whether an object is asked for something the source does not declare, which may be itself or another one.
     *
     * @param Expr\PropertyFetch|Expr\NullsafePropertyFetch|Expr\StaticPropertyFetch|Expr\MethodCall|Expr\NullsafeMethodCall|Expr\StaticCall $value Access to a member.
     * @param string $class Class-like whose code this is.
     * @return bool True when the class has undeclared parents or traits, and the member is not one its declared code provides.
     */
    private function isForeign(Expr $value, string $class): bool
    {
        if ($this->exceptions === null ? !$this->family->hasForeignCode : !$this->exceptions->yields($value)) {
            return false;
        }
        $receiver = $value instanceof Expr\StaticCall || $value instanceof Expr\StaticPropertyFetch ? $value->class : $value->var;
        if (!($receiver instanceof Node\Name ? $this->family->isNamedBy($receiver, $class) : $receiver instanceof Expr && $this->mayHold($receiver, $class))) {
            return false;
        }
        $isMethod = $value instanceof Expr\MethodCall || $value instanceof Expr\NullsafeMethodCall || $value instanceof Expr\StaticCall;
        $members = match (true) {
            !$value->name instanceof Node\Identifier => [],
            $isMethod => $this->source->methods()[$value->name->toLowerString()] ?? [],
            default => $this->source->properties()[$value->name->toString()] ?? [],
        };

        return array_filter($members, fn (MemberData $member): bool => $this->family->runs($member->class)) === [];
    }

    /**
     * Tells whether calling a method may return a kept object.
     *
     * @param Node $name Name of the method, written or computed.
     * @return bool True when a method of that name, or for a computed name any method, declares it.
     */
    private function mayReturn(Node $name): bool
    {
        return isset($this->returning[$name instanceof Node\Identifier ? $name->toLowerString() : '']);
    }

    /**
     * Tells whether an object stays kept where an expression yields it.
     *
     * @param Expr $value Expression that may be an object.
     * @param list<Node> $parents Nodes it is in.
     * @param string $class Class-like whose code this is.
     * @return bool False when the place is not known to keep it.
     */
    private function isKept(Expr $value, array $parents, string $class): bool
    {
        $parent = $parents[0] ?? null;
        if ($this->exceptions?->isKept($value, $parents, fn (Expr $receiver): ?string => $this->classOf($receiver, $class), $class) === true) {
            return true;
        }

        return match (true) {
            $parent instanceof Stmt\Expression, $parent instanceof Stmt\Echo_, $parent instanceof Stmt\Unset_, $parent instanceof Stmt\If_, $parent instanceof Stmt\ElseIf_, $parent instanceof Stmt\While_,
            $parent instanceof Stmt\Do_, $parent instanceof Stmt\For_, $parent instanceof Stmt\Switch_, $parent instanceof Stmt\Case_, $parent instanceof Stmt\Catch_, $parent instanceof Stmt\Global_,
            $parent instanceof Node\ClosureUse, $parent instanceof Node\MatchArm, $parent instanceof Node\InterpolatedStringPart, $parent instanceof Node\Scalar\InterpolatedString => true,
            $parent instanceof Expr\Assign, $parent instanceof Expr\AssignOp\Coalesce => $value === $parent->var || $this->isKeptIn($parent->var, $class),
            $parent instanceof Node\StaticVar => $value === $parent->var || !isset($this->shared[$parent->var->name]),
            $parent instanceof Node\Param => $value === $parent->var || $this->family->isKeptBy($parent->type, $class),
            $parent instanceof Stmt\Foreach_ => $value !== $parent->expr,
            $parent instanceof Expr\PropertyFetch, $parent instanceof Expr\NullsafePropertyFetch, $parent instanceof Expr\MethodCall, $parent instanceof Expr\NullsafeMethodCall, $parent instanceof Expr\ArrayDimFetch => $value === $parent->var,
            $parent instanceof Expr\StaticCall, $parent instanceof Expr\StaticPropertyFetch, $parent instanceof Expr\ClassConstFetch => $value === $parent->class,
            $parent instanceof Expr\FuncCall => true,
            $parent instanceof Expr\Clone_, $parent instanceof Expr\ErrorSuppress, $parent instanceof Expr\Ternary, $parent instanceof Expr\Match_, $parent instanceof Expr\Cast\Object_,
            $parent instanceof Expr\BooleanNot, $parent instanceof Expr\Instanceof_, $parent instanceof Expr\Isset_, $parent instanceof Expr\Empty_, $parent instanceof Expr\Print_,
            $parent instanceof Expr\Cast\Bool_, $parent instanceof Expr\Cast\Int_, $parent instanceof Expr\Cast\Double, $parent instanceof Expr\Cast\String_, $parent instanceof Expr\AssignOp\Concat => true,
            $parent instanceof Expr\BinaryOp => !$parent instanceof Expr\BinaryOp\Pipe,
            $parent instanceof Stmt\Return_ => $this->isReturned($parents, $class),
            $parent instanceof Node\Arg => $this->isPassed($parent, $parents[1] ?? null, $class),
            default => false,
        };
    }

    /**
     * Tells whether the objects in an array stay kept where an expression yields the array.
     *
     * No declared type tells what an array contains, so it may only be in a local variable, be read, or yield nothing of its elements.
     *
     * @param Expr $value Expression that may be such an array.
     * @param list<Node> $parents Nodes it is in.
     * @param string $class Class-like whose code this is.
     * @return bool False when the place is not known to keep them.
     */
    private function isArrayKept(Expr $value, array $parents, string $class): bool
    {
        $parent = $parents[0] ?? null;

        return match (true) {
            $parent instanceof Expr\Assign, $parent instanceof Expr\AssignOp\Coalesce => $value === $parent->var || ($parent->var instanceof Expr\Variable && $this->isKeptIn($parent->var, $class)),
            $parent instanceof Stmt\Foreach_ => $value === $parent->expr && !$parent->byRef && $parent->valueVar instanceof Expr\Variable && $this->isKeptIn($parent->valueVar, $class),
            $parent instanceof Node\Param => $value === $parent->var,
            $parent instanceof Node\Arg, $parent instanceof Stmt\Return_, $parent instanceof Expr\FuncCall, $parent instanceof Expr\Cast\Object_ => false,
            default => $this->isKept($value, $parents, $class),
        };
    }

    /**
     * Tells whether assigning an object keeps it.
     *
     * @param Expr $target Target of the assignment.
     * @param string $class Class-like whose code this is.
     * @return bool True for a local variable nothing else shares and an own property whose type names the class.
     */
    private function isKeptIn(Expr $target, string $class): bool
    {
        if ($target instanceof Expr\Variable) {
            return $this->isFunction && is_string($target->name) && !isset($this->shared[$target->name]);
        }
        $owner = match (true) {
            $target instanceof Expr\PropertyFetch && $target->var instanceof Expr\Variable && $target->var->name === 'this' => $class,
            $target instanceof Expr\StaticPropertyFetch && $target->class instanceof Node\Name => $this->named($target->class, $class),
            default => null,
        };
        $property = $owner === null || !($target instanceof Expr\PropertyFetch || $target instanceof Expr\StaticPropertyFetch) || !$target->name instanceof Node\Identifier ? null : $this->member($this->source->properties()[$target->name->toString()] ?? [], $owner);

        return $property !== null && $this->family->isKeptBy($property->type, $property->class);
    }

    /**
     * Tells whether returning an object keeps it.
     *
     * @param list<Node> $parents Nodes the object is in, the return statement first.
     * @param string $class Class-like whose code this is.
     * @return bool True in a function or method, but no generator, whose result type names the class. The result of a closure is not followed.
     */
    private function isReturned(array $parents, string $class): bool
    {
        foreach ($parents as $parent) {
            if ($parent instanceof Node\FunctionLike) {
                return ($parent instanceof Stmt\ClassMethod || $parent instanceof Stmt\Function_) && $this->family->isKeptBy($parent->getReturnType(), $class);
            }
        }

        return false;
    }

    /**
     * Tells whether passing an object keeps it.
     *
     * @param Node\Arg $argument Argument.
     * @param Node|null $call Call or attribute.
     * @param string $class Class-like whose code this is.
     * @return bool True when every function that may be called is known and its parameter's type names the class.
     */
    private function isPassed(Node\Arg $argument, ?Node $call, string $class): bool
    {
        $position = $call instanceof Expr\CallLike ? array_search($argument, $call->getArgs(), true) : false;
        $called = is_int($position) ? $this->called($call, $class) : [];
        if ($called === [] || $argument->unpack || array_filter(array_slice($call->getArgs(), 0, (int) $position), static fn (Node\Arg $other): bool => $other->unpack) !== []) {
            return false;
        }
        foreach ($called as $member) {
            $named = array_values(array_filter($member->parameters, static fn (Node\Param $parameter): bool => !$parameter->variadic && $parameter->var instanceof Expr\Variable && $parameter->var->name === $argument->name?->toString()));
            $last = $member->parameters === [] ? null : $member->parameters[array_key_last($member->parameters)];
            $parameter = ($argument->name === null ? $member->parameters[$position] ?? null : $named[0] ?? null) ?? ($last?->variadic === true ? $last : null);
            if ($parameter === null || $parameter->byRef || !$this->family->isKeptBy($parameter->type, $member->class)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Lists the functions of the source a call may invoke.
     *
     * @param Expr\CallLike $call Call.
     * @param string $class Class-like whose code this is.
     * @return list<MemberData> Functions, or none when others may be called.
     */
    private function called(Expr\CallLike $call, string $class): array
    {
        if ($call instanceof Expr\FuncCall) {
            return $call->name instanceof Node\Name ? $this->source->functions()[($call->name->getAttribute('namespacedName') ?? $call->name)->toLowerString()] ?? [] : [];
        }
        $receiver = match (true) {
            $call instanceof Expr\New_ && $call->class instanceof Stmt\Class_ => SourceCode::key($call->class),
            ($call instanceof Expr\New_ || $call instanceof Expr\StaticCall) && $call->class instanceof Node\Name => $this->named($call->class, $class),
            $call instanceof Expr\MethodCall, $call instanceof Expr\NullsafeMethodCall => $this->classOf($call->var, $class),
            default => null,
        };
        $name = match (true) {
            $call instanceof Expr\New_ => '__construct',
            property_exists($call, 'name') && $call->name instanceof Node\Identifier => $call->name->toLowerString(),
            default => null,
        };
        if ($receiver === null || $name === null || $receiver === '') {
            return [];
        }
        $methods = $this->source->methods()[$name] ?? [];
        $method = $this->member($methods, $receiver);
        if ($method === null) {
            return [];
        }
        $isInterface = array_filter($this->source->classes()[$receiver] ?? [], static fn (Stmt\ClassLike $declaration): bool => !$declaration instanceof Stmt\Class_) !== [];
        $family = new ClassFamily($this->source, $receiver);

        return [$method, ...array_values(array_filter($methods, static fn (MemberData $other): bool => $other !== $method && ($isInterface || $family->runs($other->class))))];
    }

    /**
     * Returns the member a class has, declared by itself or the closest parent.
     *
     * @param list<MemberData> $members Members of one name.
     * @param string $class Lower-case class name.
     * @return MemberData|null Member, or null when it is not certain, as with traits, undeclared parents and repeated declarations.
     */
    private function member(array $members, string $class): ?MemberData
    {
        $seen = [];
        while ($class !== '' && !isset($seen[$class])) {
            $seen[$class] = true;
            $declarations = $this->source->classes()[$class] ?? [];
            $own = array_values(array_filter($members, static fn (MemberData $member): bool => $member->class === $class));
            if (count($declarations) !== 1 || count($own) > 1) {
                return null;
            }
            if ($own !== []) {
                return $own[0];
            }
            $class = $declarations[0] instanceof Stmt\Class_ && $declarations[0]->getTraitUses() === [] ? $declarations[0]->extends?->toLowerString() ?? '' : '';
        }

        return null;
    }

    /**
     * Returns the class a name in code stands for.
     *
     * @param Node\Name $name Resolved name.
     * @param string $class Class-like whose code this is.
     * @return string|null Lower-case name, or null when it is not certain.
     */
    private function named(Node\Name $name, string $class): ?string
    {
        $declaration = $this->source->classes()[$class][0] ?? null;

        return match ($name->toLowerString()) {
            'self', 'static' => $declaration instanceof Stmt\Trait_ ? null : $class,
            'parent' => $declaration instanceof Stmt\Class_ ? $declaration->extends?->toLowerString() : null,
            default => $name->toLowerString(),
        };
    }

    /**
     * Returns the class that the receiver of a call certainly is an instance of.
     *
     * @param Expr $receiver Receiver.
     * @param string $class Class-like whose code this is.
     * @return string|null Lower-case name, or null when it is not known.
     */
    private function classOf(Expr $receiver, string $class): ?string
    {
        if ($receiver instanceof Expr\New_) {
            return $receiver->class instanceof Node\Name ? $this->named($receiver->class, $class) : null;
        }
        if ($receiver instanceof Expr\Variable && $receiver->name === 'this') {
            return ($this->source->classes()[$class][0] ?? null) instanceof Stmt\Trait_ ? null : $class;
        }
        if ($receiver instanceof Expr\Variable && is_string($receiver->name)) {
            return $this->declared[$receiver->name] ?? null;
        }
        $isOwn = $receiver instanceof Expr\PropertyFetch && $receiver->var instanceof Expr\Variable && $receiver->var->name === 'this' && $receiver->name instanceof Node\Identifier;
        $property = $isOwn ? $this->member($this->source->properties()[$receiver->name->toString()] ?? [], $class) : null;
        $type = $property?->type instanceof Node\NullableType ? $property->type->type : $property?->type;

        return $type instanceof Node\Name ? $this->named($type, $property->class ?? '') : null;
    }
}
