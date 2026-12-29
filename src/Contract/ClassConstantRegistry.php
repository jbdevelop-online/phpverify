<?php

declare(strict_types=1);

namespace PHPVerify\Contract;

use PhpParser\BuilderHelpers;
use PhpParser\ConstExprEvaluationException;
use PhpParser\ConstExprEvaluator;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Type\ClassConstantsInterface;

/**
 * The constants of the classes, interfaces and enums declared in the analysed source.
 *
 * A constant has a value only when its declaration is certain: every class it could be inherited from is known, and
 * its expression is evaluated by PHP itself from literals and such constants.
 */
class ClassConstantRegistry implements ClassConstantsInterface
{
    /** @var array<string, true> */
    private array $evaluating = [];

    /**
     * @param array<string, Stmt\Class_|Stmt\Interface_|Stmt\Enum_|null> $declarations Declarations by lower-case fully qualified name; null for a name declared more than once.
     */
    public function __construct(private readonly array $declarations) {}

    /** @inheritDoc */
    public function value(string $class, string $name, ?string $from, bool $restricted = true): Expr
    {
        [$owner, $group, $constant] = $this->declared($class, $name) ?? throw new UnsupportedException("Unsupported class constant {$this->described($class, $name)}: the class does not declare it.");
        if ($restricted && !$this->isVisible($group, $owner, $from)) {
            throw new UnsupportedException("Unsupported class constant {$this->described($class, $name)}: it is not visible here.");
        }
        if (isset($this->evaluating["{$owner}::{$name}"])) {
            throw new UnsupportedException("Unsupported class constant {$this->described($class, $name)}: its value refers to itself.");
        }
        $this->evaluating["{$owner}::{$name}"] = true;
        try {
            $value = $this->evaluated($constant->value, $owner);
        } catch (ConstExprEvaluationException $exception) {
            $cause = $exception->getPrevious();
            throw $cause instanceof UnsupportedException ? $cause : new UnsupportedException("Unsupported class constant {$this->described($class, $name)}: its value is not a supported constant expression.");
        } finally {
            unset($this->evaluating["{$owner}::{$name}"]);
        }

        return $group->type === null || $this->hasType($value, $group->type, $owner)
            ? $value
            : throw new UnsupportedException("Unsupported class constant {$this->described($class, $name)}: its value does not certainly have the declared type.");
    }

    /** @inheritDoc */
    public function denoted(Name $name, ?string $self): ?string
    {
        $declaration = $self === null ? null : $this->declarations[$self] ?? null;

        return match ($name->toLowerString()) {
            'self' => $self,
            'static' => $declaration instanceof Stmt\Enum_ || ($declaration instanceof Stmt\Class_ && $declaration->isFinal()) ? $self : null,
            'parent' => $declaration instanceof Stmt\Class_ ? $declaration->extends?->toLowerString() : null,
            default => $name instanceof Name\FullyQualified ? $name->toLowerString() : null,
        };
    }

    /**
     * Finds the declaration a constant is read from: that of the class itself, or the only one it inherits.
     *
     * PHP rejects a class inheriting different constants of one name, so an unknown ancestor matters only when no known one declares it.
     *
     * @param string $class Lower-case fully qualified name.
     * @param string $name Constant name.
     * @param array<string, true> $seen Classes already searched.
     * @param bool $inherited Whether a private constant is out of reach.
     * @return array{string, Stmt\ClassConst, Node\Const_}|null Declaring class, declaration and constant; null when no class declares it.
     * @throws UnsupportedException When the declaration is not certain.
     */
    private function declared(string $class, string $name, array $seen = [], bool $inherited = false): ?array
    {
        $declaration = $this->declarations[$class] ?? throw new UnsupportedException("Unsupported class constant {$this->described($class, $name)}: {$class} is " . (array_key_exists($class, $this->declarations) ? 'declared more than once.' : 'not declared in the analysed source.'));
        foreach ($declaration->getConstants() as $group) {
            foreach ($group->consts as $constant) {
                if ($constant->name->toString() === $name && !($inherited && $group->isPrivate())) {
                    return [$class, $group, $constant];
                }
            }
        }
        if ($declaration->getTraitUses() !== []) {
            throw new UnsupportedException("Unsupported class constant {$this->described($class, $name)}: a trait may declare it.");
        }
        $ancestors = match (true) {
            $declaration instanceof Stmt\Interface_ => $declaration->extends,
            $declaration instanceof Stmt\Enum_ => $declaration->implements,
            default => [...($declaration->extends === null ? [] : [$declaration->extends]), ...$declaration->implements],
        };
        $found = [];
        $uncertain = null;
        foreach (array_map(static fn (Name $ancestor): string => $ancestor->toLowerString(), $ancestors) as $ancestor) {
            if (isset($seen[$ancestor])) {
                continue;
            }
            try {
                $candidate = $this->declared($ancestor, $name, $seen + [$class => true], true);
                $found += $candidate === null ? [] : [$candidate[0] => $candidate];
            } catch (UnsupportedException $exception) {
                $uncertain ??= $exception;
            }
        }
        if (count($found) > 1) {
            throw new UnsupportedException("Unsupported class constant {$this->described($class, $name)}: more than one inherited declaration exists.");
        }

        return $found === [] && $uncertain !== null ? throw $uncertain : (array_values($found)[0] ?? null);
    }

    /**
     * Tells whether PHP lets the code of a class read a constant.
     *
     * @param Stmt\ClassConst $group Declaration.
     * @param string $owner Declaring class.
     * @param string|null $from Class whose code reads it, or null outside classes.
     * @return bool True when it is public, private to that class, or protected and declared by it or a known ancestor.
     */
    private function isVisible(Stmt\ClassConst $group, string $owner, ?string $from): bool
    {
        if ($group->isPublic() || $owner === $from) {
            return true;
        }
        $seen = [];
        while ($group->isProtected() && $from !== null && !isset($seen[$from])) {
            $seen[$from] = true;
            $declaration = $this->declarations[$from] ?? null;
            $from = $declaration instanceof Stmt\Class_ ? $declaration->extends?->toLowerString() : null;
            if ($from === $owner) {
                return true;
            }
        }

        return false;
    }

    /**
     * Evaluates the expression of a constant.
     *
     * @param Expr $expression Constant expression.
     * @param string $owner Class whose code contains it.
     * @return Expr Literal, or the fully qualified fetch of an enum case.
     * @throws ConstExprEvaluationException When PHP cannot evaluate it from literals and other constants.
     * @throws UnsupportedException When a constant it reads is not supported.
     */
    private function evaluated(Expr $expression, string $owner): Expr
    {
        if ($expression instanceof Expr\ClassConstFetch) {
            return $this->fetched($expression, $owner);
        }
        $evaluator = new ConstExprEvaluator(function (Expr $operand) use ($owner, &$evaluator): mixed {
            $value = $operand instanceof Expr\ClassConstFetch ? $this->fetched($operand, $owner) : $operand;

            return $value instanceof Expr\ClassConstFetch || $value === $operand
                ? throw new ConstExprEvaluationException("Expression of type {$value->getType()} cannot be evaluated")
                : $evaluator->evaluateDirectly($value);
        });

        return $this->literal($evaluator->evaluateSilently($expression));
    }

    /**
     * Returns the value of a constant read by the expression of another one.
     *
     * @param Expr\ClassConstFetch $fetch Class constant node.
     * @param string $owner Class whose code contains it.
     * @return Expr Literal, or the fully qualified fetch of an enum case.
     * @throws UnsupportedException When the constant is not supported.
     */
    private function fetched(Expr\ClassConstFetch $fetch, string $owner): Expr
    {
        $class = $fetch->class instanceof Name ? $this->denoted($fetch->class, $owner) : null;
        if ($class === null || !$fetch->name instanceof Node\Identifier || $fetch->name->toLowerString() === 'class') {
            throw new UnsupportedException('Unsupported class constant in a constant expression.');
        }
        $declaration = $this->declarations[$class] ?? null;
        foreach ($declaration instanceof Stmt\Enum_ ? $declaration->stmts : [] as $case) {
            if ($case instanceof Stmt\EnumCase && $case->name->toString() === $fetch->name->toString()) {
                return new Expr\ClassConstFetch(new Name\FullyQualified($declaration->namespacedName?->toString() ?? $class), $fetch->name);
            }
        }

        return $this->value($class, $fetch->name->toString(), $owner);
    }

    /**
     * Writes a value as a literal.
     *
     * @param mixed $value Result of a constant expression.
     * @return Expr Literal of the value.
     * @throws UnsupportedException When it contains a float.
     */
    private function literal(mixed $value): Expr
    {
        $values = [$value];
        array_walk_recursive($values, static fn (mixed $part) => is_float($part) ? throw new UnsupportedException('Unsupported class constant: its value is a float or overflows.') : null);

        return BuilderHelpers::normalizeValue($value);
    }

    /**
     * Tells whether a value certainly has the declared type, for which PHP neither converts nor rejects it.
     *
     * @param Expr $value Literal or enum case.
     * @param Node $type Declared type.
     * @param string $owner Class whose code declares it.
     * @return bool False also when the type is not understood.
     */
    private function hasType(Expr $value, Node $type, string $owner): bool
    {
        $constant = $value instanceof Expr\ConstFetch ? $value->name->toLowerString() : null;

        return match (true) {
            $type instanceof Node\NullableType => $constant === 'null' || $this->hasType($value, $type->type, $owner),
            $type instanceof Node\UnionType => array_filter($type->types, fn (Node $member): bool => $this->hasType($value, $member, $owner)) !== [],
            $type instanceof Name => $value instanceof Expr\ClassConstFetch && $value->class instanceof Name && $this->denoted($type, $owner) === $value->class->toLowerString(),
            $type instanceof Node\Identifier => match ($type->toLowerString()) {
                'mixed' => true,
                'int' => $value instanceof Node\Scalar\Int_,
                'string' => $value instanceof Node\Scalar\String_,
                'array', 'iterable' => $value instanceof Expr\Array_,
                'bool' => in_array($constant, ['true', 'false'], true),
                'null', 'true', 'false' => $constant === $type->toLowerString(),
                default => false,
            },
            default => false,
        };
    }

    /**
     * Names a constant in a message.
     *
     * @param string $class Lower-case fully qualified name.
     * @param string $name Constant name.
     * @return string Name as declared.
     */
    private function described(string $class, string $name): string
    {
        return (($this->declarations[$class] ?? null)?->namespacedName?->toString() ?? $class) . "::{$name}";
    }
}
