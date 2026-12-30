<?php

declare(strict_types=1);

namespace PHPVerify\Project;

/**
 * Tells whether reading a file stays within `memory_limit`.
 *
 * PHP checks the limit only between calls, but creates all tokens of a file in one. It may so pass the limit by far, and
 * ends the process without a report at `memory_hard_limit_percent` of it, so the need is estimated before.
 */
final readonly class MemoryBudget
{
    /** Bytes that a token takes at most, with its place in the list of tokens while that grows. */
    private const int TOKEN = 160;

    /** What becomes one token, or a part of one in a text with variables. */
    private const string PIECE = <<<'REGEX'
        ~\?>.*?(?:<\?|\z)|/\*.*?(?:\*/|\z)|(?://|\#(?!\[))(?:(?!\?>)[^\r\n])*+|'[^'\\]*+(?:\\.[^'\\]*+)*+'|"[^"\\$]*+(?:\\.[^"\\$]*+)*+"|[\w\\\x80-\xff]++|\s++|.~s
        REGEX;

    /**
     * Tells whether some more memory may be used.
     *
     * @param int $bytes Bytes.
     * @return bool False when they would exceed the limit.
     */
    public function holds(int $bytes): bool
    {
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));

        return $limit <= 0 || $bytes <= $limit - memory_get_usage();
    }

    /**
     * Requires that the tokens of a source fit.
     *
     * @param string $source PHP source.
     * @param string|null $path Its path, if it has one.
     * @throws MemoryLimitException When they do not.
     */
    public function admit(string $source, ?string $path = null): void
    {
        if ($this->holds(strlen($source) * self::TOKEN)) {
            return;
        }
        $pieces = preg_match_all(self::PIECE, $source);
        $needed = ($pieces === false ? strlen($source) : $pieces) * self::TOKEN;
        if (!$this->holds($needed)) {
            throw new MemoryLimitException(($path === null ? 'Reading a source' : "Reading {$path}") . ' takes about ' . intdiv($needed, 1 << 20) . ' MB, more than the memory_limit of ' . ini_get('memory_limit') . ' leaves, so nothing was established. Raise it, for example with php -d memory_limit=2G, or exclude the file.');
        }
    }
}
