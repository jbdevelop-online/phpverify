<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Type;

use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PHPVerify\Analysis\Exception\UnsupportedException;

/**
 * The class constants of the analysed source whose values are certain.
 */
interface ClassConstantsInterface
{
    /**
     * Returns the value of a class constant.
     *
     * @param string $class Lower-case fully qualified name of the class, interface or enum the constant is read from.
     * @param string $name Constant name.
     * @param string|null $from Lower-case fully qualified name of the class whose code reads it, or null outside classes.
     * @param bool $restricted Whether the visibility of the constant applies.
     * @return Expr Literal, or the fully qualified fetch of an enum case.
     * @throws UnsupportedException When the constant or its value is not certain, or the code may not read it.
     */
    public function value(string $class, string $name, ?string $from, bool $restricted = true): Expr;

    /**
     * Returns the class a relative or fully qualified name in the code of a class certainly denotes.
     *
     * @param Name $name Class name in an expression.
     * @param string|null $self Lower-case fully qualified name of the class whose code contains it, or null outside classes.
     * @return string|null Lower-case fully qualified name, or null when it is not certain.
     */
    public function denoted(Name $name, ?string $self): ?string;
}
