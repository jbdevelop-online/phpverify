<?php

declare(strict_types=1);

namespace PHPVerify\Project;

use CompileError;
use PhpParser\Error;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PhpToken;
use PHPVerify\Project\Enum\ShortTags;

/**
 * Decides whether PHP can load a source at all, and splits it into tokens.
 *
 * PHP parses a file before it runs any of it, so that a file with a syntax error declares nothing. An application may use another
 * version of PHP, so an error counts only when the parser for the newest version finds one too. Where a short tag stands
 * outside code, only that parser can read the source both ways.
 */
final readonly class SourceSyntax
{
    private Parser $newest;

    private ShortTagParser $ambiguous;

    /**
     * @param MemoryBudget $memory Refuses sources that take more memory than there is.
     */
    public function __construct(private MemoryBudget $memory = new MemoryBudget())
    {
        $this->newest = (new ParserFactory())->createForNewestSupportedVersion();
        $this->ambiguous = new ShortTagParser();
    }

    /**
     * Tells whether a file may declare anything.
     *
     * @param string $source PHP source.
     * @return bool False when it is no valid PHP, whether short tags start code or not. True when that cannot be told.
     */
    public function mayLoad(string $source): bool
    {
        if (strlen($source) > SourceText::WHOLE) {
            return true;
        }
        try {
            return array_filter($this->readings($source), is_array(...)) !== [];
        } catch (MemoryLimitException|NestedTagException) {
            return true;
        }
    }

    /**
     * Splits a source into tokens in every way in which PHP may read it.
     *
     * @param string $source PHP source.
     * @return non-empty-list<list<PhpToken>|null> Tokens, or null for a reading that is no valid PHP. Several only where a short tag stands outside code.
     * @throws MemoryLimitException When the tokens do not fit.
     * @throws NestedTagException When it cannot be told how PHP reads it.
     */
    public function readings(string $source): array
    {
        $this->memory->admit($source);
        try {
            $tokens = @PhpToken::tokenize($source, TOKEN_PARSE);
            $isValid = true;
        } catch (CompileError) {
            $tokens = @PhpToken::tokenize($source);
            $isValid = false;
        }
        if (!ShortTags::divide($source, $tokens)) {
            return [$isValid || $this->isAccepted($source) ? $tokens : null];
        }
        unset($tokens);

        return array_map(fn (ShortTags $tags): ?array => $this->ambiguous->tokens($source, $tags), ShortTags::cases());
    }

    /**
     * Tells whether a source is valid for the newest version of PHP.
     *
     * @param string $source PHP source.
     * @return bool True when it is.
     */
    private function isAccepted(string $source): bool
    {
        try {
            $this->newest->parse($source);
        } catch (Error) {
            return false;
        }

        return true;
    }
}
