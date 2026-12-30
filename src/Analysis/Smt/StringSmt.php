<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Smt;

/**
 * SMT terms of string functions that are defined by recursion.
 */
final class StringSmt
{
    /** Characters trim() removes by default. */
    private const string SPACE = '(re.union (re.range "\u{9}" "\u{b}") (str.to_re "\u{d}") (str.to_re "\u{0}") (str.to_re " "))';

    /** Strings is_numeric() accepts: a decimal number with an optional sign, fraction and exponent, and white space around it. */
    private const string NUMERIC = '(re.++ (re.* ' . self::BLANK . ') (re.opt (re.union (str.to_re "+") (str.to_re "-"))) (re.union (re.++ (re.+ ' . self::DIGIT . ') (re.opt (re.++ (str.to_re ".") (re.* ' . self::DIGIT . ')))) (re.++ (str.to_re ".") (re.+ ' . self::DIGIT . '))) (re.opt (re.++ (re.union (str.to_re "e") (str.to_re "E")) (re.opt (re.union (str.to_re "+") (str.to_re "-"))) (re.+ ' . self::DIGIT . '))) (re.* ' . self::BLANK . '))';

    /** White space allowed around a number. */
    private const string BLANK = '(re.union (re.range "\u{9}" "\u{d}") (str.to_re " "))';

    private const string DIGIT = '(re.range "0" "9")';

    /**
     * Lists the definitions the terms use.
     *
     * @return array<string, string> SMT command by the name it defines.
     */
    public static function declarations(): array
    {
        $cased = static fn (string $name, int $first, int $last, int $shift): string => "(define-fun-rec {$name} ((s String)) String (ite (= (str.len s) 0) \"\" (str.++ (let ((c (str.to_code (str.at s 0)))) (ite (and (<= {$first} c) (<= c {$last})) (str.from_code (+ c {$shift})) (str.at s 0))) ({$name} (str.substr s 1 (- (str.len s) 1))))))";

        return [
            'php_lower' => $cased('php_lower', 65, 90, 32),
            'php_upper' => $cased('php_upper', 97, 122, -32),
            'php_ltrim' => '(define-fun-rec php_ltrim ((s String)) String (ite (str.in_re (str.at s 0) ' . self::SPACE . ') (php_ltrim (str.substr s 1 (- (str.len s) 1))) s))',
            'php_rtrim' => '(define-fun-rec php_rtrim ((s String)) String (ite (str.in_re (str.at s (- (str.len s) 1)) ' . self::SPACE . ') (php_rtrim (str.substr s 0 (- (str.len s) 1))) s))',
            'php_implode' => '(define-fun-rec php_implode ((g String) (v (Array Int String)) (n Int)) String (ite (<= n 0) "" (ite (= n 1) (select v 0) (str.++ (php_implode g v (- n 1)) g (select v (- n 1))))))',
        ];
    }

    /**
     * Removes white space at the ends of a string.
     *
     * @param string $string String term.
     * @param bool $start Whether at the start.
     * @param bool $end Whether at the end.
     * @return string String term.
     */
    public static function trimmed(string $string, bool $start, bool $end): string
    {
        $string = $start ? SmtBuilder::apply('php_ltrim', $string) : $string;

        return $end ? SmtBuilder::apply('php_rtrim', $string) : $string;
    }

    /**
     * Changes the ASCII letters of a string to small or capital ones.
     *
     * @param string $string String term.
     * @param bool $upper Whether to capital letters.
     * @return string String term.
     */
    public static function inCase(string $string, bool $upper): string
    {
        $literal = SmtTerm::stringValue($string);

        return $literal === null ? SmtBuilder::apply($upper ? 'php_upper' : 'php_lower', $string) : SmtBuilder::string($upper ? strtoupper($literal) : strtolower($literal));
    }

    /**
     * Builds the condition that a string denotes a number, as is_numeric() tests.
     *
     * @param string $string String term.
     * @return string Boolean SMT term.
     */
    public static function isNumeric(string $string): string
    {
        return SmtBuilder::apply('str.in_re', $string, self::NUMERIC);
    }

    /**
     * Joins the values of an array of strings.
     *
     * @param string $separator String term.
     * @param string $array Term of an array whose values are strings.
     * @return string String term.
     */
    public static function joined(string $separator, string $array): string
    {
        return PhpArraySmt::bind([$array], static fn (string $a): string => "(php_implode {$separator} (arr_values {$a}) " . PhpArraySmt::count($a) . ')');
    }
}
