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

    /**
     * Lists the definitions the terms use.
     *
     * @return array<string, string> SMT command by the name it defines.
     */
    public static function declarations(): array
    {
        return [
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
