<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Smt;

use PHPVerify\Analysis\Semantics\FloatSemantics;

/**
 * Builds SMT-LIB terms; syntax is fixed by the SMT-LIB standard, so this class holds no policy.
 */
final class SmtBuilder
{
    /** Function choosing between a condition and a stronger one. */
    private const string EXAMPLED = 'exampled';

    /**
     * Returns the SMT-LIB true literal.
     *
     * @return string Term that always holds.
     */
    public static function true(): string
    {
        return 'true';
    }

    /**
     * Returns the SMT-LIB false literal.
     *
     * @return string Term that never holds.
     */
    public static function false(): string
    {
        return 'false';
    }

    /**
     * Returns a Boolean literal.
     *
     * @param bool $value Value.
     * @return string SMT term.
     */
    public static function boolean(bool $value): string
    {
        return $value ? self::true() : self::false();
    }

    /**
     * Builds a conjunction, dropping trivially true operands.
     *
     * @param string ...$terms Boolean terms.
     * @return string Conjunction, or true when no operand remains.
     */
    public static function and(string ...$terms): string
    {
        return self::fold('and', self::true(), $terms);
    }

    /**
     * Builds a disjunction, dropping trivially false operands.
     *
     * @param string ...$terms Boolean terms.
     * @return string Disjunction, or false when no operand remains.
     */
    public static function or(string ...$terms): string
    {
        return self::fold('or', self::false(), $terms);
    }

    /**
     * Negates a term, simplifying literal operands.
     *
     * @param string $term Boolean term.
     * @return string Negated term.
     */
    public static function not(string $term): string
    {
        return match ($term) {
            self::true() => self::false(),
            self::false() => self::true(),
            default => self::apply('not', $term),
        };
    }

    /**
     * Builds an implication, simplifying a trivially true conclusion.
     *
     * @param string $premise Boolean premise.
     * @param string $conclusion Boolean conclusion.
     * @return string Implication term.
     */
    public static function implies(string $premise, string $conclusion): string
    {
        return $conclusion === self::true() ? self::true() : self::apply('=>', $premise, $conclusion);
    }

    /**
     * Selects between two terms of one sort, simplifying equal and Boolean literal operands.
     *
     * @param string $condition Boolean term.
     * @param string $whenTrue Term where the condition holds.
     * @param string $whenFalse Term elsewhere.
     * @return string Selected term.
     */
    public static function select(string $condition, string $whenTrue, string $whenFalse): string
    {
        return match (true) {
            $whenTrue === $whenFalse => $whenTrue,
            $whenTrue === self::true() => self::or($condition, $whenFalse),
            $whenFalse === self::false() => self::and($condition, $whenTrue),
            default => self::apply('ite', $condition, $whenTrue, $whenFalse),
        };
    }

    /**
     * Binds a name to a value within a body, so the body can refer to the value without repeating it.
     *
     * @param string $name Bound symbol; it must not occur free in the value's context.
     * @param string $value Term bound to the name.
     * @param string $body Term in which the name denotes the value.
     * @return string SMT let term.
     */
    public static function let(string $name, string $value, string $body): string
    {
        return '(let ((' . $name . ' ' . $value . ')) ' . $body . ')';
    }

    /**
     * Builds the condition that some values of symbols satisfy a term.
     *
     * @param array<string, string> $symbols SMT sort by symbol.
     * @param string $body Boolean SMT term.
     * @return string Boolean SMT term.
     */
    public static function exists(array $symbols, string $body): string
    {
        $bindings = array_map(static fn (string $symbol, string $sort): string => "({$symbol} {$sort})", array_keys($symbols), $symbols);

        return $symbols === [] ? $body : '(exists (' . implode(' ', $bindings) . ") {$body})";
    }

    /**
     * Returns a symbol that occurs in none of the terms, so a let binding it captures none of their symbols.
     *
     * @param string $stem Symbol prefix, such as `s!`, which no generated constant uses.
     * @param list<string> $terms Terms the binding encloses.
     * @return string Stem followed by the first number found in no term.
     */
    public static function unusedName(string $stem, array $terms): string
    {
        $text = implode(' ', $terms);
        $number = 0;
        while (str_contains($text, $stem . $number)) {
            ++$number;
        }

        return $stem . $number;
    }

    /**
     * Formats a PHP byte string as an SMT-LIB string literal, one character per byte.
     *
     * Printable ASCII other than the quote and backslash is written as is, every other byte as a `\u{..}` escape.
     *
     * @param string $bytes PHP string.
     * @return string SMT string literal.
     */
    public static function string(string $bytes): string
    {
        $characters = array_map(
            static fn (string $byte): string => preg_match('/^[\x20-\x7e]$/', $byte) === 1 && $byte !== '"' && $byte !== '\\'
                ? $byte
                : sprintf('\\u{%x}', ord($byte)),
            $bytes === '' ? [] : str_split($bytes),
        );

        return '"' . implode('', $characters) . '"';
    }

    /**
     * Builds the condition that a string consists of bytes, without a quantifier; solvers prove less with it than with byteString().
     *
     * @param string $term SMT string term.
     * @return string Boolean SMT term.
     */
    public static function isByteString(string $term): string
    {
        return self::apply('str.in_re', $term, '(re.* (re.range "\u{0}" "\u{ff}"))');
    }

    /**
     * Builds a condition that a solver may replace by a stronger one when it looks for an example.
     *
     * @param string $condition Boolean SMT term.
     * @param string $stronger Boolean SMT term that implies it.
     * @return string Boolean SMT term, which must not be negated.
     */
    public static function exampled(string $condition, string $stronger): string
    {
        return self::apply(self::EXAMPLED, $condition, $stronger);
    }

    /**
     * Tells whether a formula has such conditions.
     *
     * @param string $formula Boolean SMT term.
     * @return bool True when it does.
     */
    public static function isExampled(string $formula): bool
    {
        return str_contains($formula, '(' . self::EXAMPLED . ' ');
    }

    /**
     * Builds the constraint that a string consists of bytes: characters in the range 0 to 255.
     *
     * @param string $term SMT string term.
     * @return string Boolean SMT term.
     */
    public static function byteString(string $term): string
    {
        $index = self::unusedName('c!', [$term]);

        return "(forall (({$index} Int)) (=> (and (<= 0 {$index}) (< {$index} (str.len {$term}))) (<= (str.to_code (str.at {$term} {$index})) 255)))";
    }

    /**
     * Formats an integer as an SMT-LIB numeral.
     *
     * @param int $value Integer value.
     * @return string Non-negative numeral or negation of one.
     */
    public static function integer(int $value): string
    {
        return $value < 0 ? self::apply('-', substr((string) $value, 1)) : (string) $value;
    }

    /**
     * Applies an SMT-LIB operator to operands.
     *
     * @param string $operator SMT-LIB function symbol.
     * @param string ...$operands Operand terms.
     * @return string Application term.
     */
    public static function apply(string $operator, string ...$operands): string
    {
        return '(' . implode(' ', [$operator, ...$operands]) . ')';
    }

    /**
     * Combines operands with an associative operator, removing its neutral element.
     *
     * @param string $operator SMT-LIB function symbol.
     * @param string $neutral Neutral element of the operator.
     * @param list<string> $terms Operand terms.
     * @return string Combined term.
     */
    private static function fold(string $operator, string $neutral, array $terms): string
    {
        $terms = array_values(array_filter($terms, static fn (string $term): bool => $term !== $neutral));

        return match (count($terms)) {
            0 => $neutral,
            1 => $terms[0],
            default => self::apply($operator, ...$terms),
        };
    }

    /**
     * Lists the declarations a script using these terms must contain before its constants.
     *
     * @param string $script Rest of the script, which decides whether those of rarer terms are needed.
     * @param bool $examples Whether to replace conditions by the stronger ones given with exampled().
     * @return list<string> SMT-LIB declarations.
     */
    public static function preamble(string $script, bool $examples = false): array
    {
        $optional = [
            'Value' => ValueSmt::declaration(),
            'approx_int' => '(declare-fun approx_int (String) Int)',
            'approx_float' => '(declare-fun approx_float (String) ' . FloatSemantics::SORT . ')',
            'approx_round' => '(declare-fun approx_round (' . FloatSemantics::SORT . ' Int) ' . FloatSemantics::SORT . ')',
            'approx_format' => '(declare-fun approx_format (' . FloatSemantics::SORT . ' Int String String) String)',
            'approx_match' => '(declare-fun approx_match (String String) Value)',
            'open_int' => '(declare-fun open_int (Int) Int)',
            'open_value' => '(declare-fun open_value (Int) Value)',
            'open_string' => '(declare-fun open_string (Int) String)',
            ...StringSmt::declarations(),
            self::EXAMPLED => '(define-fun ' . self::EXAMPLED . ' ((all Bool) (example Bool)) Bool ' . ($examples ? 'example)' : 'all)'),
        ];
        $needsValues = str_contains($script, 'val.') || str_contains($script, 'of.') || str_contains($script, 'approx_match') || str_contains($script, 'open_value');
        $needed = array_filter($optional, static fn (string $name): bool => str_contains($script, $name) || ($needsValues && $name === 'Value'), ARRAY_FILTER_USE_KEY);

        return ['(declare-datatypes (T) ((Nullable null (some (some_value T)))))', ...PhpArraySmt::declarations(), ...array_values($needed)];
    }

    /**
     * Returns the sort of values that are null or of the inner sort.
     *
     * @param string $inner SMT sort of the non-null values.
     * @return string SMT sort.
     */
    public static function nullableSort(string $inner): string
    {
        return "(Nullable {$inner})";
    }

    /**
     * Returns the null value of a nullable sort.
     *
     * @param string $sort Nullable SMT sort.
     * @return string SMT term.
     */
    public static function null(string $sort): string
    {
        return "(as null {$sort})";
    }

    /**
     * Wraps a non-null value in its nullable sort.
     *
     * The constructor is qualified with its sort, which solvers cannot always infer for parametric datatypes.
     *
     * @param string $term SMT term of the inner value.
     * @param string $sort Nullable SMT sort.
     * @return string SMT term.
     */
    public static function some(string $term, string $sort): string
    {
        return "((as some {$sort}) {$term})";
    }

    /**
     * Tests whether a nullable value is null, by comparison with the null of its sort rather than a recognizer, which solvers may resolve to another instance of the datatype.
     *
     * @param string $term SMT term of a nullable sort.
     * @param string $sort Nullable SMT sort.
     * @return string Boolean SMT term.
     */
    public static function isNull(string $term, string $sort): string
    {
        return self::apply('=', $term, self::null($sort));
    }

    /**
     * Returns the inner value of a non-null nullable value; unspecified for null.
     *
     * @param string $term SMT term of a nullable sort.
     * @return string SMT term of the inner sort.
     */
    public static function nonNull(string $term): string
    {
        return "(some_value {$term})";
    }
}
