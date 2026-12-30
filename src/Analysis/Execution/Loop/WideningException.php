<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution\Loop;

use PHPVerify\Analysis\Type\TypeInterface;

/**
 * An iteration gives variables values that their types at the loop head do not admit, although wider types do.
 */
final class WideningException extends \Exception
{
    /**
     * @param array<string, TypeInterface> $types Wider types by variable name.
     * @param \Throwable $cause Why the loop is not supported with the present types.
     */
    public function __construct(public readonly array $types, \Throwable $cause)
    {
        parent::__construct($cause->getMessage(), previous: $cause);
    }
}
