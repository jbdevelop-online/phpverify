<?php

declare(strict_types=1);

namespace PHPVerify\Project\Enum;

use PhpToken;

/**
 * What the opening tag `<?` means, which the setting `short_open_tag` of an application decides.
 *
 * It is a tag only outside code. Where that is depends on everything before it, so only tokens show it.
 */
enum ShortTags
{
    /** It is text. */
    case Text;

    /** It starts code. */
    case Code;

    /** An opening tag that starts code under every setting. */
    private const string LONG = '<\?(?:=|php(?:[ \t\r\n]|\z))';

    /**
     * Lists the meanings that may make a difference for a source.
     *
     * @param string $source PHP source.
     * @return non-empty-list<self> Both where `<?` occurs, even if only in a string or comment.
     */
    public static function in(string $source): array
    {
        return preg_match('~(?!' . self::LONG . ')<\?~i', $source) === 0 ? [self::Text] : self::cases();
    }

    /**
     * Tells whether a source has a short tag outside its code, so that its meaning matters.
     *
     * The first such tag shows whatever the setting of the running PHP is: as a tag or in the text.
     *
     * @param string $source PHP source.
     * @param array<PhpToken> $tokens Its tokens as the running PHP splits it.
     * @return bool True when it has one.
     */
    public static function divide(string $source, array $tokens): bool
    {
        if (count(self::in($source)) === 1) {
            return false;
        }
        foreach ($tokens as $token) {
            if (self::isIn($token)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Tells whether a token is a short tag or text with one.
     *
     * @param PhpToken|null $token Token.
     * @return bool True when it is.
     */
    public static function isIn(?PhpToken $token): bool
    {
        return $token !== null && (($token->id === T_OPEN_TAG && $token->text === '<?') || ($token->id === T_INLINE_HTML && str_contains($token->text, '<?')));
    }

    /**
     * Tells whether a source starts with a short tag.
     *
     * @param string $source Source starting with an opening tag.
     * @return bool False for a tag that starts code under every setting.
     */
    public static function start(string $source): bool
    {
        return preg_match('~\A' . self::LONG . '~i', $source) === 0;
    }

    /**
     * Returns a regular expression for what starts code in text.
     *
     * @return string Expression that looks ahead by the length of `<?php ` at most.
     */
    public function pattern(): string
    {
        return $this === self::Text ? '~' . self::LONG . '~i' : '~<\?~';
    }
}
