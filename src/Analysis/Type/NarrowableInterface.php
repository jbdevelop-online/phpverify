<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Type;

use PHPVerify\Analysis\Data\ExpressionData;

/**
 * Type whose values tests such as `$x !== null` and `is_int($x)` restrict to a part of it.
 */
interface NarrowableInterface
{
    /**
     * Restricts a value of this type to what the code before it leaves possible.
     *
     * @param ExpressionData $value Value of this type.
     * @param list<string> $facts Boolean SMT terms that hold where the value is used.
     * @return ExpressionData The value, of a narrower type if the facts exclude some.
     */
    public function narrow(ExpressionData $value, array $facts): ExpressionData;
}
