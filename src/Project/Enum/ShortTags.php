<?php

declare(strict_types=1);

namespace PHPVerify\Project\Enum;

/**
 * What the opening tag `<?` means, which the setting `short_open_tag` of an application decides.
 */
enum ShortTags
{
    /** It is text. */
    case Text;

    /** It starts code. */
    case Code;

    /** An opening tag that is neither `<?php` nor `<?=`. */
    private const string SHORT = '~<\?(?!=|php(?:[ \t\r\n]|\z))~i';

    /**
     * Lists the meanings that make a difference for a source.
     *
     * @param string $source PHP source.
     * @return non-empty-list<self> Both only where a short tag occurs.
     */
    public static function in(string $source): array
    {
        return preg_match(self::SHORT, $source) === 0 ? [self::Text] : self::cases();
    }

    /**
     * Rewrites a source so that PHP reads it with this meaning, whatever the setting is.
     *
     * @param string $source PHP source.
     * @return string Source without short tags.
     */
    public function normalize(string $source): string
    {
        return (string) preg_replace(self::SHORT, $this === self::Text ? '<!' : '<?php ', $source);
    }

    /**
     * Converts a position in a rewritten source to the one in the source.
     *
     * @param string $source PHP source.
     * @param int $position Position after normalize(), between two tokens.
     * @return int Position before it.
     */
    public function original(string $source, int $position): int
    {
        if ($this === self::Text) {
            return $position;
        }
        $added = strlen('<?php ') - strlen('<?');
        preg_match_all(self::SHORT, $source, $tags, PREG_OFFSET_CAPTURE);
        $before = 0;
        foreach ($tags[0] as [, $offset]) {
            if ($offset + $before * $added >= $position) {
                break;
            }
            $before++;
        }

        return $position - $before * $added;
    }

    /**
     * Returns a regular expression for what starts code.
     *
     * @return string Expression that looks ahead by the length of `<?php ` at most.
     */
    public function pattern(): string
    {
        return $this === self::Text ? '~<\?(?:=|php(?:[ \t\r\n]|\z))~i' : '~<\?~';
    }
}
