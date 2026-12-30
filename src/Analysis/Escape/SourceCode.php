<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Escape;

use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PHPVerify\Analysis\Data\InvocationData;
use PHPVerify\Analysis\Escape\Data\CodeUnitData;
use PHPVerify\Analysis\Escape\Data\MemberData;
use PHPVerify\Analysis\Heap\CallableEnum;
use PHPVerify\Analysis\Heap\InvocationReader;
use PHPVerify\Analysis\SourceTreeInterface;

/**
 * An analysed source, indexed by what its code uses and declares, once and only when someone asks.
 */
final class SourceCode
{
    /** @var list<CodeUnitData> */
    private array $units = [];

    /** @var array<string, list<Stmt\ClassLike>> Named class-likes by lower-case name. */
    private array $classes = [];

    /** @var array<string, list<MemberData>> */
    private array $functions = [];

    /** @var array<string, list<MemberData>> */
    private array $methods = [];

    /** @var array<string, list<MemberData>> */
    private array $properties = [];

    /** @var array<string, Node> First occurrence of every string, in lower case. */
    private array $strings = [];

    /** @var array<string, true> Lower-case names of the classes the source catches or throws. */
    private array $thrown = [];

    private readonly CalledValues $calledValues;

    private bool $callsComputed = false;

    private bool $isIndexed = false;

    /**
     * @param list<SourceTreeInterface> $source The whole source.
     * @param InvocationReader $invocations Reader of calls through callables.
     */
    public function __construct(private readonly array $source, private readonly InvocationReader $invocations = new InvocationReader())
    {
        $this->calledValues = new CalledValues();
    }

    /** @return list<SourceTreeInterface> The files. */
    public function trees(): array
    {
        return $this->source;
    }

    /**
     * Indexes the source before its first use.
     *
     * @return self This object.
     */
    private function indexed(): self
    {
        foreach ($this->isIndexed ? [] : $this->source as $tree) {
            foreach (self::divided($tree->nodes()) as $position => $unit) {
                $this->addUnit($tree, $position, ...$unit);
            }
        }
        $this->isIndexed = true;

        return $this;
    }

    /** @return list<CodeUnitData> All code. */
    public function units(): array
    {
        return $this->indexed()->units;
    }

    /** @return array<string, list<Stmt\ClassLike>> Named class-likes by lower-case name, with none of their members but the traits they use; several when a name is declared repeatedly. */
    public function classes(): array
    {
        return $this->indexed()->classes;
    }

    /** @return array<string, list<MemberData>> Functions by lower-case fully qualified name. */
    public function functions(): array
    {
        return $this->indexed()->functions;
    }

    /** @return array<string, list<MemberData>> Methods of all class-likes by lower-case name. */
    public function methods(): array
    {
        return $this->indexed()->methods;
    }

    /** @return array<string, list<MemberData>> Properties of all class-likes by name. */
    public function properties(): array
    {
        return $this->indexed()->properties;
    }

    /** @return array<string, Node> Strings, and literal parts of strings, in lower case with their first occurrence. */
    public function strings(): array
    {
        return $this->indexed()->strings;
    }

    /** @return array<string, true> Lower-case names of the classes the source catches or throws. */
    public function thrown(): array
    {
        return $this->indexed()->thrown;
    }

    /** @return CalledValues Parameters and properties whose values the source calls. */
    public function calledValues(): CalledValues
    {
        return $this->indexed()->calledValues;
    }

    /** @return bool Whether PHP or the code calls something the code does not name. */
    public function callsComputed(): bool
    {
        return $this->indexed()->callsComputed;
    }

    /**
     * Divides a file into units, always in the same way.
     *
     * @param list<Node> $nodes Nodes of the file or of a namespace in it.
     * @param string $namespace Namespace they are in.
     * @return list<array{list<Node>, string, bool, string, Stmt\ClassLike|null}> For each its nodes, the lower-case name of the class-like it is a member of or an empty string, whether it is a function, its namespace, and the class-like that it is the first unit of.
     */
    private static function divided(array $nodes, string $namespace = ''): array
    {
        $units = $outside = [];
        foreach ($nodes as $node) {
            if ($node instanceof Stmt\Namespace_) {
                array_push($units, ...self::divided(array_values($node->stmts), $node->name?->toLowerString() ?? ''));
            } elseif ($node instanceof Stmt\Function_) {
                $units[] = [[$node], '', true, $namespace, null];
            } elseif ($node instanceof Stmt\ClassLike) {
                $others = array_values(array_filter($node->stmts, static fn (Stmt $member): bool => !$member instanceof Stmt\ClassMethod));
                $units[] = [[...$others, ...$node->attrGroups], self::key($node), false, $namespace, $node];
                foreach ($node->getMethods() as $method) {
                    $units[] = [[$method], self::key($node), true, $namespace, null];
                }
            } else {
                $outside[] = $node;
            }
        }

        return $outside === [] ? $units : [...$units, [$outside, '', false, $namespace, null]];
    }

    /**
     * Records a unit with the names and strings in it, and declarations nested in it.
     *
     * @param SourceTreeInterface $tree File.
     * @param int $position Position of the unit in it.
     * @param list<Node> $nodes Nodes.
     * @param string $class Lower-case name of the class-like it is a member of, or an empty string.
     * @param bool $isFunction Whether it is a function or method.
     * @param string $namespace Namespace it is in.
     * @param Stmt\ClassLike|null $declaration Class-like that it is the first unit of.
     */
    private function addUnit(SourceTreeInterface $tree, int $position, array $nodes, string $class, bool $isFunction, string $namespace, ?Stmt\ClassLike $declaration): void
    {
        if ($declaration !== null) {
            $this->index($declaration, true);
        }
        $finder = new NodeFinder();
        $contracts = array_filter($finder->findInstanceOf($nodes, Node\Attribute::class), static fn (Node\Attribute $attribute): bool => str_starts_with($attribute->name->toLowerString(), 'phpverify\\'));
        $ignored = array_fill_keys(array_map(spl_object_id(...), $finder->findInstanceOf($contracts, Node\Scalar\String_::class)), true);
        $names = $members = $called = [];
        $all = array_values($finder->findInstanceOf($nodes, Node::class));
        foreach ($all as $node) {
            $invocations = $this->invocations->read($node);
            $this->callsComputed = $this->callsComputed || array_filter($invocations, static fn (InvocationData $invocation): bool => $invocation->kind() === CallableEnum::Computed) !== [];
            array_push($called, ...$invocations);
            $this->thrown += self::thrownBy($node);
            $members += $node instanceof Expr\New_ ? ['__construct' => true] : [];
            $members += $invocations !== [] || ($node instanceof Expr\FuncCall && !$node->name instanceof Node\Name) ? ['' => true] : [];
            if ($node instanceof Node\Name) {
                $names[$node->toLowerString()] = true;
                $members[strtolower($node->getLast())] = true;
            } elseif ($node instanceof Expr\PropertyFetch || $node instanceof Expr\NullsafePropertyFetch || $node instanceof Expr\StaticPropertyFetch
                || $node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall || $node instanceof Expr\StaticCall) {
                $members[$node->name instanceof Node\Identifier ? $node->name->toLowerString() : ''] = true;
            } elseif (($node instanceof Node\Scalar\String_ || $node instanceof Node\InterpolatedStringPart) && !isset($ignored[spl_object_id($node)])) {
                $this->strings[strtolower($node->value)] ??= $node;
            } elseif ($node instanceof Expr\BinaryOp\Concat && self::text($node) !== null) {
                $this->strings[strtolower(self::text($node))] ??= $node;
            } elseif ($node instanceof Node\Scalar\MagicConst\Namespace_) {
                $this->strings["{$namespace}\\"] ??= $node;
            } elseif ($node instanceof Stmt\ClassLike || $node instanceof Stmt\Function_) {
                $names[$node instanceof Stmt\ClassLike ? self::key($node) : ''] = true;
                $this->index($node, $isFunction && $node === $nodes[0]);
            }
        }
        $isFunctionUnit = $isFunction && $nodes[0] instanceof Node\FunctionLike;
        $this->calledValues->add($isFunctionUnit ? substr((string) strrchr('\\' . self::functionKey($nodes[0]), '\\'), 1) : '', $isFunctionUnit ? array_values($nodes[0]->getParams()) : [], $all, $called);
        $this->units[] = new CodeUnitData(static fn (): array => self::divided($tree->nodes())[$position][0], $class, $isFunction, $names, $members, $nodes === [] ? '' : self::functionKey($nodes[0]));
    }

    /**
     * Lists the classes a node throws or catches.
     *
     * @param Node $node Any node.
     * @return array<string, true> Lower-case names as keys.
     */
    private static function thrownBy(Node $node): array
    {
        $names = match (true) {
            $node instanceof Stmt\Catch_ => $node->types,
            $node instanceof Expr\Throw_ && $node->expr instanceof Expr\New_ && $node->expr->class instanceof Node\Name => [$node->expr->class],
            default => [],
        };

        return array_fill_keys(array_map(static fn (Node\Name $name): string => $name->toLowerString(), array_filter($names, static fn (Node\Name $name): bool => !$name->isSpecialClassName())), true);
    }

    /**
     * Joins the literal strings of a concatenation.
     *
     * @param Expr $value Expression.
     * @return string|null Text, or null when a part is no literal string.
     */
    private static function text(Expr $value): ?string
    {
        if (!$value instanceof Expr\BinaryOp\Concat) {
            return $value instanceof Node\Scalar\String_ ? $value->value : null;
        }
        [$left, $right] = [self::text($value->left), self::text($value->right)];

        return $left === null || $right === null ? null : $left . $right;
    }

    /**
     * Records what a declaration makes available to other code.
     *
     * @param Stmt\ClassLike|Stmt\Function_ $declaration Declaration at any place.
     * @param bool $isDivided Whether its functions are units of their own.
     */
    private function index(Stmt\ClassLike|Stmt\Function_ $declaration, bool $isDivided): void
    {
        if ($declaration instanceof Stmt\Function_) {
            $name = self::functionKey($declaration);
            $this->functions[$name][] = new MemberData($name, '', $declaration->returnType, array_values($declaration->params), $isDivided);

            return;
        }
        $class = self::key($declaration);
        if ($declaration->name !== null) {
            $header = clone $declaration;
            $header->stmts = $declaration->getTraitUses();
            $this->classes[$class][] = $header;
        }
        foreach ($declaration->getProperties() as $property) {
            foreach ($property->props as $item) {
                $this->properties[$item->name->toString()][] = new MemberData($item->name->toString(), $class, $property->type, hasUnit: $property->hooks === []);
            }
        }
        foreach ($declaration->getMethods() as $method) {
            $this->methods[$method->name->toLowerString()][] = new MemberData($method->name->toLowerString(), $class, $method->returnType, array_values($method->params), $isDivided, $method->stmts === null);
            foreach ($method->params as $parameter) {
                if ($parameter->isPromoted() && $parameter->var instanceof Expr\Variable && is_string($parameter->var->name)) {
                    $this->properties[$parameter->var->name][] = new MemberData($parameter->var->name, $class, $parameter->type, hasUnit: $parameter->hooks === []);
                }
            }
        }
    }

    /**
     * Names a function or method.
     *
     * @param Node $function Function or method.
     * @return string Lower-case name, fully qualified for a function; an empty string for other nodes.
     */
    private static function functionKey(Node $function): string
    {
        return match (true) {
            $function instanceof Stmt\Function_ => $function->namespacedName?->toLowerString() ?? $function->name->toLowerString(),
            $function instanceof Stmt\ClassMethod => $function->name->toLowerString(),
            default => '',
        };
    }

    /**
     * Names a class-like. An anonymous class goes by the class it extends, whose type its objects have.
     *
     * @param Stmt\ClassLike $class Class-like.
     * @return string Lower-case fully qualified name, or an empty string for an anonymous class that extends none.
     */
    public static function key(Stmt\ClassLike $class): string
    {
        return $class->name === null
            ? ($class instanceof Stmt\Class_ ? $class->extends?->toLowerString() ?? '' : '')
            : $class->namespacedName?->toLowerString() ?? $class->name->toLowerString();
    }
}
