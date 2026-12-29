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
 * Decides whether PHP can load a source at all.
 *
 * PHP parses a file before it runs any of it, so that a file with a syntax error declares nothing. An application may use another
 * version of PHP, so an error counts only when the parser for the newest version finds one too.
 */
final readonly class SourceSyntax
{
    private Parser $newest;

    /**
     * @param MemoryBudget $memory Refuses sources that take more memory than there is.
     */
    public function __construct(private MemoryBudget $memory = new MemoryBudget())
    {
        $this->newest = (new ParserFactory())->createForNewestSupportedVersion();
    }

    /**
     * Tells whether a file may declare anything.
     *
     * @param string $source PHP source.
     * @return bool False when it is no valid PHP, whether short tags start code or not. True when it is too large to tell.
     */
    public function mayLoad(string $source): bool
    {
        if (strlen($source) > SourceText::WHOLE) {
            return true;
        }
        try {
            foreach (ShortTags::in($source) as $tags) {
                if ($this->tokens($tags->normalize($source)) !== null) {
                    return true;
                }
            }
        } catch (MemoryLimitException) {
            return true;
        }

        return false;
    }

    /**
     * Splits a source into tokens.
     *
     * @param string $source PHP source without short tags.
     * @return list<PhpToken>|null Tokens, or null when it is no valid PHP.
     * @throws MemoryLimitException When the tokens do not fit.
     */
    public function tokens(string $source): ?array
    {
        $this->memory->admit($source);
        try {
            return @PhpToken::tokenize($source, TOKEN_PARSE);
        } catch (CompileError) {
            try {
                $this->newest->parse($source);
            } catch (Error) {
                return null;
            }

            return @PhpToken::tokenize($source);
        }
    }
}
