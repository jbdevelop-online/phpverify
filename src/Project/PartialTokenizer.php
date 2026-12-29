<?php

declare(strict_types=1);

namespace PHPVerify\Project;

use Generator;
use PhpToken;
use PHPVerify\Project\Data\CodeEndData;
use PHPVerify\Project\Enum\ShortTags;

/**
 * Splits long sources and archives into tokens, a part at a time.
 *
 * A part ends after a statement or block outside strings and parentheses. Up to there its tokens are those of the whole source,
 * since only what is open at the end of a part depends on what follows.
 */
final readonly class PartialTokenizer
{
    /** Bytes of the first part, which doubles while no statement ends in it. */
    private const int SHORTEST = 1 << 14;

    /** Bytes of the longest part in which some statement ends. */
    private const int LONGEST = 1 << 16;

    /** Where the code of an archive ends. */
    private const string HALT = '~__halt_compiler~i';

    /**
     * @param MemoryBudget $memory Refuses parts that take more memory than there is.
     */
    public function __construct(private MemoryBudget $memory = new MemoryBudget()) {}

    /**
     * Reads one source.
     *
     * @param SourceText $text PHP source.
     * @param ShortTags $tags What short tags mean.
     * @return Generator<int, list<PhpToken>, mixed, int|null> Tokens. Returns where the data after `__halt_compiler` begins, or null without it.
     * @throws UnloadableException When PHP cannot load it, which makes the tokens before meaningless.
     * @throws MemoryLimitException When a part does not fit.
     */
    public function source(SourceText $text, ShortTags $tags): Generator
    {
        $end = yield from $this->code($text, $tags, 0);
        if ($end?->isHalted === false) {
            throw new UnloadableException($text->find(self::HALT, $end->position));
        }

        return $end?->position;
    }

    /**
     * Reads the sources in the data of an archive, where each begins at an opening tag after something that is no PHP.
     *
     * @param SourceText $text Archive.
     * @param ShortTags $tags What short tags mean.
     * @param int $offset Where the data begins.
     * @return iterable<iterable<list<PhpToken>>> Tokens of each source, which must be read in order.
     * @throws MemoryLimitException When a part does not fit.
     */
    public function archived(SourceText $text, ShortTags $tags, int $offset): iterable
    {
        while ($text->find($tags->pattern(), $offset) !== null) {
            $code = $this->code($text, $tags, $offset);
            yield $code;
            $end = $code->getReturn();
            if ($end === null) {
                return;
            }
            $offset = $end->position;
        }
    }

    /**
     * Reads code until something that no code contains.
     *
     * @param SourceText $text Source.
     * @param ShortTags $tags What short tags mean.
     * @param int $offset Where to look for its opening tag.
     * @return Generator<int, list<PhpToken>, mixed, CodeEndData|null> Tokens. Returns where the code ends before the text does.
     * @throws MemoryLimitException When a part does not fit.
     */
    private function code(SourceText $text, ShortTags $tags, int $offset): Generator
    {
        $nesting = '';
        $length = self::SHORTEST;
        $isText = true;
        while (true) {
            $offset = $isText ? $text->find($tags->pattern(), $offset) : $offset;
            if ($offset === null || $offset >= $text->size) {
                return null;
            }
            $prefix = $isText ? '' : '<?php ';
            $part = $text->part($offset, $length);
            $source = $prefix . $tags->normalize($part);
            $this->memory->admit($source);
            $tokens = @PhpToken::tokenize($source);
            $isLast = $offset + strlen($part) >= $text->size;
            [$count, $end, $after] = $this->complete($tokens, $nesting, $isLast);
            if ($count === 0 && $end === null) {
                $length *= 2;
                continue;
            }
            $next = $tokens[$count] ?? null;
            $position = $next === null ? $text->size : $offset + $tags->original($part, $next->pos - strlen($prefix));
            $isText = $count > 0 && $tokens[$count - 1]->is(T_CLOSE_TAG);
            yield array_slice($tokens, 0, $count);
            unset($tokens);
            if ($end !== null) {
                return new CodeEndData($position + ($end->text === '<' ? 0 : strlen($end->text)), $end->is(T_HALT_COMPILER));
            }
            if ($isLast) {
                return null;
            }
            $nesting = $after;
            $offset = $position;
            $length = min($length * 2, self::LONGEST);
        }
    }

    /**
     * Selects the tokens of a part that do not depend on what follows it.
     *
     * @param list<PhpToken> $tokens Tokens of the part.
     * @param string $nesting What is open before them, as nested() describes it.
     * @param bool $isLast Whether nothing follows.
     * @return array{int, PhpToken|null, string} Their number, the token at which all code ends if there is one, and what is open after them.
     */
    private function complete(array $tokens, string $nesting, bool $isLast): array
    {
        $open = $after = $nesting;
        $count = 0;
        foreach ($tokens as $index => $token) {
            $next = $tokens[$index + 1] ?? null;
            $startsSource = $token->text === '<' && $next?->text === '?' && $next->pos === $token->pos + 1;
            $changed = $startsSource || $token->is([T_BAD_CHARACTER, T_HALT_COMPILER]) ? null : self::nested($open, $token);
            if ($changed === null) {
                return [$index, $token, $open];
            }
            $open = $changed;
            if ($next !== null && $token->is([';', '}', T_CLOSE_TAG]) && strpbrk($open, '"`<(') === false) {
                [$count, $after] = [$index + 1, $open];
            }
        }

        return $isLast ? [count($tokens), null, $open] : [$count, null, $after];
    }

    /**
     * Follows what strings, blocks and parentheses are open.
     *
     * @param string $open Their first characters from outside to inside, where `<` stands for a heredoc.
     * @param PhpToken $token Next token.
     * @return string|null What is open after it, or null when it closes something else.
     */
    private static function nested(string $open, PhpToken $token): ?string
    {
        $last = substr($open, -1);
        $closed = match (true) {
            $token->is(['"', 'b"', 'B"']) => $last === '"' ? '"' : null,
            $token->is('`') => $last === '`' ? '`' : null,
            $token->is(T_END_HEREDOC) => '<',
            $token->is('}') => '{',
            $token->is(')') => '(',
            default => null,
        };
        if ($closed !== null) {
            return $last === $closed ? substr($open, 0, -1) : null;
        }

        return $open . match (true) {
            $token->is(['"', 'b"', 'B"']) => '"',
            $token->is('`') => '`',
            $token->is(T_START_HEREDOC) => '<',
            $token->is(['{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES]) => '{',
            $token->is('(') => '(',
            default => '',
        };
    }
}
