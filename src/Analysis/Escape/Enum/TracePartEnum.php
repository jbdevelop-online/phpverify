<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Escape\Enum;

/**
 * What a value taken from a call stack is, which decides what reading it gives.
 */
enum TracePartEnum
{
    /** The list of calls. */
    case Stack;

    /** One call, which PHP describes under keys of its own. */
    case Call;

    /** An argument or object of a call, or all of them. Its keys come from the application and tell nothing. */
    case Content;

    /** Keys under which a call has a text or number. */
    private const array DESCRIPTION = ['file', 'line', 'function', 'type'];

    /**
     * Tells what an element is.
     *
     * @param string|null $key Its key, or null when that is no literal string.
     * @return self|null Part, or null for a text or number.
     */
    public function element(?string $key = null): ?self
    {
        return match ($this) {
            self::Stack => self::Call,
            self::Call => in_array($key, self::DESCRIPTION, true) ? null : self::Content,
            self::Content => self::Content,
        };
    }

    /**
     * Tells what the keys are, which only an iterator among the arguments may choose freely.
     *
     * @return self|null Part, or null for texts and numbers.
     */
    public function key(): ?self
    {
        return $this === self::Content ? self::Content : null;
    }
}
