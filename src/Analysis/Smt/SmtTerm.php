<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Smt;

/**
 * Reads the structure of terms SmtBuilder builds.
 */
final class SmtTerm
{
    /**
     * Splits an application into its operator and operands.
     *
     * @param string $term SMT term.
     * @return list<string> Operator followed by the operands; the term alone when it is no application.
     */
    public static function parts(string $term): array
    {
        if (!str_starts_with($term, '(')) {
            return [$term];
        }
        $parts = [''];
        $depth = 0;
        $last = strlen($term) - 1;
        for ($position = 1; $position < $last;) {
            $length = match ($term[$position]) {
                '"' => (strpos($term, '"', $position + 1) ?: $last) + 1 - $position,
                '(', ')', ' ' => 1,
                default => strcspn($term, '()" ', $position),
            };
            $token = substr($term, $position, $length);
            $depth += ['(' => 1, ')' => -1][$token] ?? 0;
            if ($token === ' ' && $depth === 0) {
                $parts[] = '';
            } else {
                $parts[array_key_last($parts)] .= $token;
            }
            $position += $length;
        }

        return $parts;
    }

    /**
     * Tells whether a condition contains the negation of a term among the conditions it consists of, and so excludes it.
     *
     * @param string $condition Boolean SMT term.
     * @param string $excluded Boolean SMT term.
     * @return bool False when the negation is not written out, even if it follows.
     */
    public static function excludes(string $condition, string $excluded): bool
    {
        return str_contains($condition, $excluded) && in_array([$excluded, false], self::literals($condition), true);
    }

    /**
     * Tells whether a condition holds only where another one does, as its form shows.
     *
     * @param string $condition Boolean SMT term.
     * @param string $implied Boolean SMT term.
     * @return bool True when the condition requires the other one literally.
     */
    public static function implies(string $condition, string $implied): bool
    {
        return str_contains($condition, $implied) && in_array([$implied, true], self::literals($condition), true);
    }

    /**
     * Lists the conditions a condition consists of, each with the value it must have.
     *
     * @param string $condition Boolean SMT term.
     * @param bool $holds Whether the condition holds; its negation is divided otherwise.
     * @return list<array{string, bool}> Terms that cannot be divided further, and their values.
     */
    public static function literals(string $condition, bool $holds = true): array
    {
        $parts = self::parts($condition);
        $operands = array_slice($parts, 1);

        return match (true) {
            $parts[0] === 'not' => self::literals($operands[0], !$holds),
            $parts[0] === ($holds ? 'and' : 'or') => array_merge(...array_map(static fn (string $operand): array => self::literals($operand, $holds), $operands)),
            $parts[0] === '=>' && !$holds => [...self::literals($operands[0]), ...self::literals($operands[1], false)],
            default => [[$condition, $holds]],
        };
    }

    /**
     * Lists the names a term uses, operators and numerals included.
     *
     * @param string $term SMT term.
     * @return list<string> Distinct names; the content of string literals is left out.
     */
    public static function names(string $term): array
    {
        preg_match_all('/[^\s()"]+/', (string) preg_replace('/"[^"]*"/', ' ', $term), $matches);

        return array_values(array_unique($matches[0]));
    }

    /**
     * Tells whether a term is an integer literal as SmtBuilder::integer() writes it.
     *
     * @param string $term SMT term.
     * @return bool True for a numeral or a negated one.
     */
    public static function isInteger(string $term): bool
    {
        return preg_match('/^(\d+|\(- \d+\))$/D', $term) === 1;
    }

    /**
     * Returns the value of an integer literal.
     *
     * @param string $term SMT term.
     * @return int|null Value, or null for another term and a number outside the range of int.
     */
    public static function integerValue(string $term): ?int
    {
        $value = self::isInteger($term) ? filter_var((string) preg_replace('/^\(- (\d+)\)$/D', '-$1', $term), FILTER_VALIDATE_INT) : false;

        return $value === false ? null : $value;
    }

    /**
     * Returns the bytes of a string literal.
     *
     * @param string $term SMT term.
     * @return string|null Bytes, or null for another term and a string with characters that are no bytes.
     */
    public static function stringValue(string $term): ?string
    {
        if (preg_match('/^"(?:[^"]|"")*"$/D', $term) !== 1) {
            return null;
        }
        $isBytes = true;
        $value = preg_replace_callback('/\\\\u(?:\{([0-9a-fA-F]{1,5})\}|([0-9a-fA-F]{4}))/', static function (array $match) use (&$isBytes): string {
            $code = (int) hexdec($match[1] !== '' ? $match[1] : $match[2]);
            $isBytes = $isBytes && $code < 256;

            return chr($code % 256);
        }, str_replace('""', '"', substr($term, 1, -1)));

        return $isBytes ? $value : null;
    }

    /**
     * Returns the value a nullable term certainly holds, as SmtBuilder::some() writes it.
     *
     * @param string $term SMT term of a nullable sort.
     * @param string $sort Its nullable sort.
     * @return string|null Term of the value, or null when the term is not written that way.
     */
    public static function present(string $term, string $sort): ?string
    {
        $parts = self::parts($term);

        return count($parts) === 2 && $term === SmtBuilder::some($parts[1], $sort) ? $parts[1] : null;
    }

    /**
     * Puts another body under the bindings of a `let` term.
     *
     * @param string $let Term SmtBuilder::let() builds.
     * @param string $body Term that may use the names it binds.
     * @return string SMT term.
     */
    public static function rebind(string $let, string $body): string
    {
        return '(let ' . self::parts($let)[1] . " {$body})";
    }
}
