<?php

declare(strict_types=1);

namespace PHPVerify\Project;

use PhpParser\ErrorHandler;
use PhpParser\Lexer;
use PhpParser\Lexer\Emulative;
use PhpParser\PhpVersion;
use PhpParser\Token;
use PhpToken;
use PHPVerify\Project\Enum\ShortTags;

/**
 * Splits a source into the tokens PHP makes of it with a given meaning of short tags, whatever the setting of the running PHP.
 *
 * Outside code, the next opening tag of that meaning starts code. PHP itself splits the code, up to a closing tag that a
 * short one follows. The source is never changed, so a tag in a comment or string stays what it is.
 */
final class ShortTagLexer extends Lexer
{
    /** Opening tag after which PHP continues in code, and which takes the place of a short one. */
    public const string OPENING = '<?php ';

    /** Bytes in which the end of code is looked for first. */
    private const int SHORTEST = 1 << 8;

    private readonly Lexer $lexer;

    /**
     * @param ShortTags $tags What short tags mean.
     * @param PhpVersion $version Version of PHP whose tokens are wanted.
     */
    public function __construct(private readonly ShortTags $tags, PhpVersion $version)
    {
        $this->lexer = new Emulative($version);
    }

    /**
     * @inheritDoc
     * @throws NestedTagException When it cannot tell how PHP reads the source.
     */
    public function tokenize(string $code, ?ErrorHandler $errorHandler = null): array
    {
        $text = SourceText::of($code);
        $tokens = [];
        $line = 1;
        for ($offset = 0; ($start = $text->find($this->tags->pattern(), $offset)) !== null; $offset = $end) {
            $end = $this->end($text, $start);
            if ($start > $offset) {
                $tokens[] = $html = new Token(T_INLINE_HTML, substr($code, $offset, $start - $offset), $line, $offset);
                $line = $html->getEndLine();
            }
            $isShort = ShortTags::start(substr($code, $start, strlen(self::OPENING)));
            $moved = $start - ($isShort ? strlen(self::OPENING) - strlen('<?') : 0);
            $found = $this->lexer->tokenize($isShort ? self::OPENING . substr($code, $start + strlen('<?'), $end - $start - strlen('<?')) : substr($code, $start, $end - $start), $errorHandler);
            $last = array_pop($found);
            foreach ($found as $index => $token) {
                $token->pos = $index === 0 ? $start : $token->pos + $moved;
                $token->line += $line - 1;
                $token->text = $index === 0 && $isShort ? '<?' : $token->text;
                $tokens[] = $token;
            }
            $line += ($last?->line ?? 1) - 1;
        }
        if ($offset < strlen($code)) {
            $tokens[] = $html = new Token(T_INLINE_HTML, substr($code, $offset), $line, $offset);
            $line = $html->getEndLine();
        }
        $tokens[] = new Token(0, "\0", $line, strlen($code));

        return $tokens;
    }

    /**
     * Finds where code ends because a short tag follows.
     *
     * @param SourceText $text Source.
     * @param int $start Position of the opening tag.
     * @return int Position after the closing tag, or the end of the source.
     */
    private function end(SourceText $text, int $start): int
    {
        for ($length = self::SHORTEST; true; $length *= 2) {
            $part = $text->part($start, $length);
            $added = ShortTags::start($part) ? strlen(self::OPENING) - strlen('<?') : 0;
            $tokens = @PhpToken::tokenize($added === 0 ? $part : self::OPENING . substr($part, strlen('<?')));
            $open = '';
            foreach ($tokens as $index => $token) {
                $open = $token->is(T_HALT_COMPILER) ? null : Nesting::after($open, $token);
                if ($open === null) {
                    return $text->size;
                }
                if ($token->id === T_CLOSE_TAG && Nesting::isDivided($tokens, $index, $open)) {
                    return $start + $tokens[$index + 1]->pos - $added;
                }
            }
            if ($start + $length >= $text->size) {
                return $text->size;
            }
        }
    }
}
