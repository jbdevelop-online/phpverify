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
}
