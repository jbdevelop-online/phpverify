<?php

declare(strict_types=1);

namespace PHPVerify\Project;

use PhpToken;
use PHPVerify\Project\Enum\ShortTags;

/**
 * Follows what strings, blocks and parentheses are open in the tokens of a source.
 *
 * They are described by their first characters from outside to inside, where `<` stands for a heredoc.
 */
final class Nesting
{
    /** Identifiers of tokens that are one character. Text outside code may read the same, but has another identifier. */
    private const int QUOTE = 34;

    private const int BACKTICK = 96;

    private const int BRACE = 123;

    private const int BRACE_END = 125;

    private const int PARENTHESIS = 40;

    private const int PARENTHESIS_END = 41;

    /**
     * Follows one token.
     *
     * @param string $open What is open before it.
     * @param PhpToken $token Token.
     * @return string|null What is open after it, or null when it closes something else.
     */
    public static function after(string $open, PhpToken $token): ?string
    {
        return match ($token->id) {
            self::QUOTE => str_ends_with($open, '"') ? substr($open, 0, -1) : $open . '"',
            self::BACKTICK => str_ends_with($open, '`') ? substr($open, 0, -1) : $open . '`',
            T_START_HEREDOC => $open . '<',
            T_END_HEREDOC => self::without($open, '<'),
            self::BRACE, T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES => $open . '{',
            self::BRACE_END => self::without($open, '{'),
            self::PARENTHESIS => $open . '(',
            self::PARENTHESIS_END => self::without($open, '('),
            default => $open,
        };
    }

    /**
     * Closes what was opened last.
     *
     * @param string $open What is open.
     * @param string $character What is to be closed.
     * @return string|null What remains open, or null when something else was opened last.
     */
    private static function without(string $open, string $character): ?string
    {
        return str_ends_with($open, $character) ? substr($open, 0, -1) : null;
    }

    /**
     * Tells whether a short tag follows a closing one, before or after some text.
     *
     * From there on the tokens show what the setting of the running PHP makes of the tag, not what another one does. PHP reads
     * what follows like the start of a source, unless a string is open.
     *
     * @param list<PhpToken> $tokens Tokens.
     * @param int $index Position of a closing tag.
     * @return bool True when it does.
     */
    public static function isDivided(array $tokens, int $index): bool
    {
        $next = $tokens[$index + 1] ?? null;

        return ShortTags::isIn($next) || ($next?->is(T_INLINE_HTML) === true && ShortTags::isIn($tokens[$index + 2] ?? null));
    }

    /**
     * Tells whether a string is open.
     *
     * @param string $open What is open.
     * @return bool True also in code inside a string.
     */
    public static function isInString(string $open): bool
    {
        return strpbrk($open, '"`<') !== false;
    }
}
