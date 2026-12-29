<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler;

use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Type\ClassConstantsInterface;
use PHPVerify\Analysis\Type\EnumModelsInterface;
use PHPVerify\Analysis\Type\EnumType;

/**
 * What the class names and class constants in the analysed code denote, shared by the program and contract compilers.
 */
final class NameScope
{
    /** Attribute of a class constant node: lower-case fully qualified name of the class whose code contains it. */
    public const string ENCLOSING_CLASS = 'enclosingClass';

    private ?EnumModelsInterface $enums = null;

    private ?ClassConstantsInterface $constants = null;

    private ?string $self = null;

    /**
     * Starts a new analysis.
     *
     * @param EnumModelsInterface|null $enums Enums of the analysed source; null when it is not known.
     * @param string|null $self Lower-case fully qualified name of the class or enum whose code is analysed, which `self` denotes.
     * @param ClassConstantsInterface|null $constants Class constants of the analysed source; null when none are known.
     */
    public function begin(?EnumModelsInterface $enums, ?string $self = null, ?ClassConstantsInterface $constants = null): void
    {
        $this->enums = $enums;
        $this->constants = $constants;
        $this->self = $self;
    }

    /**
     * Returns the enum a name certainly denotes. Enums are final, so `static` is `self` in their code.
     *
     * @param Name $name Class name in an expression.
     * @return EnumType|null Enum type, or null when the name is not fully qualified or relative, or not an enum of the source.
     */
    public function enum(Name $name): ?EnumType
    {
        $key = match (true) {
            $name instanceof Name\FullyQualified => $name->toLowerString(),
            in_array($name->toLowerString(), ['self', 'static'], true) => $this->self,
            default => null,
        };

        return $key === null ? null : $this->enums?->find($key);
    }

    /**
     * Returns the value of a class constant that is not an enum case.
     *
     * @param Expr\ClassConstFetch $fetch Class constant node.
     * @param bool $restricted Whether the visibility of the constant applies.
     * @return Expr|null Literal or fully qualified enum case, or null when the class is not certain or constants are not known.
     * @throws UnsupportedException When the constant or its value is not certain, or the code may not read it.
     */
    public function constant(Expr\ClassConstFetch $fetch, bool $restricted): ?Expr
    {
        $class = $fetch->class instanceof Name ? $this->constants?->denoted($fetch->class, $this->self) : null;

        return $class === null || !$fetch->name instanceof Identifier || $fetch->name->toLowerString() === 'class'
            ? null
            : $this->constants?->value($class, $fetch->name->toString(), $fetch->getAttribute(self::ENCLOSING_CLASS) ?? $this->self, $restricted);
    }
}
