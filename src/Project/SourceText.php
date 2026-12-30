<?php

declare(strict_types=1);

namespace PHPVerify\Project;

/**
 * The contents of a file, of which only the part that is needed is in memory.
 */
final readonly class SourceText
{
    /** Bytes of the longest source that is read, parsed or split into tokens as a whole. */
    public const int WHOLE = 1 << 20;

    /** Bytes of the longest match that find() is certain to see. */
    private const int OVERLAP = 64;

    /**
     * @param \Closure(int, int): string $read Returns the bytes at an offset, up to a number of them.
     * @param int $size Bytes of all.
     */
    private function __construct(private \Closure $read, public int $size) {}

    /**
     * Describes contents in memory.
     *
     * @param string $source Contents.
     * @return self Text.
     */
    public static function of(string $source): self
    {
        return new self(static fn (int $offset, int $length): string => substr($source, $offset, $length), strlen($source));
    }

    /**
     * Describes a file, read at once only when it is short.
     *
     * @param string $path Path or URL of a stream that can be read at any position.
     * @return self|null Text, or null when it cannot be read.
     */
    public static function at(string $path): ?self
    {
        $size = is_readable($path) ? filesize($path) : false;
        if ($size === false) {
            return null;
        }
        if ($size > self::WHOLE) {
            return new self(static fn (int $offset, int $length): string => (string) file_get_contents($path, offset: $offset, length: $length), $size);
        }
        $source = file_get_contents($path);

        return $source === false ? null : self::of($source);
    }

    /**
     * Returns a part.
     *
     * @param int $offset Its first byte.
     * @param int $length Bytes, of which fewer exist at the end.
     * @return string Part.
     */
    public function part(int $offset, int $length): string
    {
        return $offset >= $this->size ? '' : ($this->read)($offset, $length);
    }

    /**
     * Returns all if that is not too long.
     *
     * @return string|null Contents, or null when only parts may be read.
     */
    public function whole(): ?string
    {
        return $this->size > self::WHOLE ? null : $this->part(0, self::WHOLE);
    }

    /**
     * Finds the next match of an expression.
     *
     * @param string $pattern Regular expression matching few bytes.
     * @param int $offset Where to begin.
     * @return int|null Position of the match, or null without one.
     */
    public function find(string $pattern, int $offset = 0): ?int
    {
        for (; $offset < $this->size; $offset += self::WHOLE) {
            $part = $this->part($offset, self::WHOLE + self::OVERLAP);
            if (preg_match($pattern, $part, $match, PREG_OFFSET_CAPTURE) === 1 && $match[0][1] < self::WHOLE) {
                return $offset + $match[0][1];
            }
        }

        return null;
    }
}
