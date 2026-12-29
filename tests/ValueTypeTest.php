<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPVerify\Solver\Z3Solver;
use PHPVerify\SourceVerifier;
use PHPVerify\VerificationStatus;

require_once __DIR__ . '/PhpComparisonTestCase.php';

/**
 * Floats, unions, untyped values, casts and the functions on them.
 */
final class ValueTypeTest extends PhpComparisonTestCase
{
    private const string PRELUDE = '<?php use PHPVerify\{Ensures, Requires}; ';

    /** @param list<mixed> $inputs */
    #[DataProvider('phpCases')]
    public function testMatchesPhp(string $body, string $type, array $inputs, string $returns): void
    {
        $this->assertMatchesPhp($body, $type, $inputs, $returns);
    }

    /** @return iterable<string, array{string, string, list<mixed>, string}> Body, type of `$x`, its values, return type. */
    public static function phpCases(): iterable
    {
        $floats = [0.0, 1.0, -1.5, 0.1, 1e308, INF, -INF];
        $mixed = [null, true, false, 0, 7, -3, 0.0, 2.5, '', '0', 'abc'];
        $strings = ['', '0', '12', '-7', '007', 'abc', ' a b ', "\t\n x\0", '-0', '999999999999999'];

        yield 'float addition rounds' => ['return $x + 0.2;', 'float', $floats, 'float'];
        yield 'float subtraction' => ['return 1 - $x;', 'float', $floats, 'float'];
        yield 'float multiplication' => ['return $x * 3;', 'float', $floats, 'float'];
        yield 'float negation' => ['return -$x;', 'float', $floats, 'float'];
        yield 'float order' => ['return $x < 0.3 ? 1 : ($x >= 1 ? 2 : 3);', 'float', $floats, 'int'];
        yield 'float and int equality' => ['return $x == 1;', 'float', $floats, 'bool'];
        yield 'float and int identity' => ['return $x === 1;', 'float', $floats, 'bool'];
        yield 'float condition' => ['return $x ? 1 : 2;', 'float', $floats, 'int'];
        yield 'spaceship' => ['return $x <=> 0.1;', 'float', $floats, 'int'];
        yield 'int returned as a float' => ['return $x;', 'int', [0, 5, -5], 'float'];
        yield 'int returned as a float or string stays an int in neither' => ['return $x;', 'int', [0, 5], 'float|string'];
        yield 'floor, ceil and abs' => ['return floor($x) + ceil($x) * 10 + abs($x);', 'float', [0.0, 1.5, -1.5, 0.1], 'float'];
        yield 'float predicates' => ['return is_nan($x) || is_infinite($x) || !is_finite($x);', 'float', $floats, 'bool'];
        yield 'float to int' => ['return (int) $x;', 'float', [0.0, 1.9, -1.9, 1e15], 'int'];
        yield 'int to float' => ['return (float) $x;', 'int', [0, 3, PHP_INT_MAX, PHP_INT_MIN], 'float'];

        yield 'type tests' => ['return is_int($x) ? 1 : (is_string($x) ? 2 : (is_float($x) ? 3 : (is_bool($x) ? 4 : ($x === null ? 5 : 6))));', 'mixed', $mixed, 'int'];
        yield 'type tests without a declared type' => ['return is_int($x) ? 1 : (is_scalar($x) ? 2 : 3);', '', $mixed, 'int'];
        yield 'a tested value has its type' => ['if (is_string($x)) { return strlen($x); } if (is_int($x)) { return $x + 1; } return 0;', 'mixed', $mixed, 'int'];
        yield 'a guard clause restricts later code' => ['if (!is_int($x) && !is_float($x)) { return 0; } return $x > 0 ? 1 : 2;', 'mixed', $mixed, 'int'];
        yield 'truth of a scalar' => ['return $x ? 1 : 0;', 'null|bool|int|float|string', $mixed, 'int'];
        yield 'negation of a scalar' => ['return !$x;', 'null|bool|int|float|string', $mixed, 'bool'];
        yield 'coalescing of an untyped value' => ['return $x ?? "none";', 'mixed', $mixed, 'mixed'];
        yield 'identity of an untyped value' => ['return $x === 0 || $x === "0" || $x === null;', 'mixed', $mixed, 'bool'];
        yield 'arithmetic on int or float' => ['return $x * 2;', 'int|float', [3, -3, 1.5, 0.1], 'int|float'];
        yield 'false or an int' => ['return $x === false ? -1 : $x;', 'int|false', [false, 0, 4], 'int'];
        yield 'a value of a property type' => ['return is_array($x) ? count($x) : -1;', 'mixed', [null, 5, 'a'], 'int'];
        yield 'match on types' => ['return match (true) { is_int($x) => 1, is_string($x) => 2, default => 3 };', 'mixed', $mixed, 'int'];

        yield 'cast of a string to int' => ['return (int) $x;', 'string', ['0', '12', '-7', '007', 'abc', '', '999999999999999'], 'int'];
        yield 'cast of an untyped value to bool' => ['return (bool) $x;', 'null|bool|int|float|string', $mixed, 'bool'];
        yield 'cast to string' => ['return (string) $x;', 'null|bool|int|string', [null, true, false, 0, 7, -3, '', 'abc'], 'string'];
        yield 'strval and intval' => ['return strval($x) . intval($x);', 'null|bool|int', [null, true], 'string'];
        yield 'interpolation' => ['return "a{$x}b$x";', 'int|string|null', [null, 7], 'string'];
        yield 'cast to array' => ['return count((array) $x);', 'null|bool|int|string', [null, false, 0, 'abc'], 'int'];

        yield 'trim' => ['return trim($x);', 'string', $strings, 'string'];
        yield 'ltrim and rtrim' => ['return ltrim($x) . "|" . rtrim($x);', 'string', $strings, 'string'];
        yield 'substr with a negative offset' => ['return substr($x, -2);', 'string', $strings, 'string'];
        yield 'substr with a negative length' => ['return substr($x, 1, -1);', 'string', $strings, 'string'];
        yield 'substr beyond the end' => ['return substr($x, 3, 2);', 'string', $strings, 'string'];
        yield 'substr of nothing from the end' => ['return substr($x, -20, 3);', 'string', $strings, 'string'];
        yield 'strpos' => ['return strpos($x, "a");', 'string', $strings, 'int|false'];
        yield 'strpos of nothing' => ['return strpos($x, "");', 'string', $strings, 'int|false'];
        yield 'implode' => ['return implode(", ", [$x, "b", $x]);', 'string', ['', 'a', '"'], 'string'];
        yield 'implode of ints' => ['return implode("-", [$x, 2]);', 'int', [0, 5, -1], 'string'];
        yield 'strict in_array' => ['return in_array($x, [1, "1", null], true);', 'mixed', [null, 1, "1", 1.0, true], 'bool'];
        yield 'elements of different types' => ['$a = ["n" => $x, "s" => "t", "f" => 1.5]; $a["s"] = $x; return $a["n"] + $a["s"];', 'int', [0, 3], 'int'];
        yield 'constants' => ['return $x > \PHP_INT_MAX - 1 ? \INF : \PHP_FLOAT_EPSILON;', 'int', [0, PHP_INT_MAX], 'float'];
        yield 'no return' => ['if ($x > 0) { return 1; }', 'int', [0, 1], ''];
    }

    #[DataProvider('statuses')]
    public function testStatus(VerificationStatus $status, string $source, string $message = ''): void
    {
        $results = (new SourceVerifier(new Z3Solver()))->verify((str_starts_with($source, 'namespace') ? '<?php ' : self::PRELUDE) . $source);
        $result = $results[array_key_last($results)];

        self::assertSame($status, $result->status, $result->message);
        self::assertStringContainsString($message, $result->message);
    }

    /** @return iterable<string, array{0: VerificationStatus, 1: string, 2?: string}> */
    public static function statuses(): iterable
    {
        $verified = VerificationStatus::Verified;
        $disproved = VerificationStatus::Disproved;
        $unknown = VerificationStatus::Unknown;

        yield 'floats are not exact numbers' => [$disproved, '#[Ensures(\'$result === 0.3\')] function f(): float { return 0.1 + 0.2; }'];
        yield 'float addition is not associative' => [$disproved, '#[Ensures(\'$result\')] function f(float $a, float $b, float $c): bool { return ($a + $b) + $c === $a + ($b + $c); }'];
        yield 'a float may be NAN' => [$disproved, '#[Ensures(\'$result\')] function f(float $a): bool { return $a === $a; }'];
        yield 'NAN passes no comparison' => [$verified, '#[Ensures(\'!is_nan($a) || $result === 2\')] function f(float $a): int { return $a < 1.0 ? 1 : 2; }'];
        foreach ([
            'if' => 'if ($a) { return 1; } return 2;',
            'while' => 'while ($a) { return 1; } return 2;',
            'conditional' => 'return $a ? 1 : 2;',
            'conjunction' => 'return $a && true ? 1 : 2;',
            'negation' => 'return !$a === true ? 1 : 2;',
            'cast' => 'return (bool) $a === true ? 1 : 2;',
            'empty' => 'return empty($a) === true ? 1 : 2;',
            'switch' => 'switch (true) { case $a: return 1; } return 2;',
        ] as $name => $body) {
            yield "PHP warns when NAN is tested: {$name}" => [$unknown, "#[Ensures('true')] function f(?float \$a): int { {$body} }", '$a'];
            yield "a float that is not NAN is tested: {$name}" => [$verified, "#[Requires('!is_nan(\$a)')] #[Ensures('true')] function f(float \$a): int { {$body} }"];
        }
        yield 'NAN of a union is tested' => [$unknown, '#[Ensures(\'true\')] function f(int|float|null $a): bool { return !$a; }', '`!$a`'];
        yield 'a union tested after its NAN is excluded' => [$verified, '#[Ensures(\'true\')] function f(int|float|null $a): bool { return is_float($a) || !$a; }'];
        yield 'a comparison with null does not warn about NAN' => [$verified, '#[Ensures(\'$result === ($a === 0.0)\')] function f(float $a): bool { return $a == null; }'];
        yield 'an empty array beside another value' => [$verified, '#[Ensures(\'$result === []\')] function f(int $a) { return [[], $a][0]; }'];
        yield 'an empty array of a local array is no number' => [$unknown, '#[Ensures(\'true\')] function f(int $a): int { return [[], $a][0] - 1; }'];
        yield 'an empty array beside another is falsy' => [$verified, '#[Ensures(\'!$result\')] function f(string $a): bool { return (bool) [$a, []][1]; }'];
        yield 'digits of a float are not modelled' => [$unknown, '#[Ensures(\'true\')] function f(float $a): string { return "" . $a; }', 'Unsupported conversion of a float to a string'];
        yield 'an infinite float is no int' => [$unknown, '#[Ensures(\'true\')] function f(float $a): int { return (int) $a; }', 'Cannot establish operation safety'];
        yield 'inexact division stays unsafe' => [$unknown, '#[Ensures(\'true\')] function f(int $a): int|float { return $a / 2; }'];
        yield 'array identity depends on copies with NAN' => [$unknown, '#[Ensures(\'true\')] function f(array $a): bool { return $a === $a; }', 'NAN'];

        yield 'an untyped value is anything' => [$disproved, '#[Ensures(\'is_int($result)\')] function f($x) { return $x; }'];
        yield 'PHPDoc of an untyped value is not trusted' => [$unknown, '/** @param int $x */ #[Ensures(\'true\')] function f($x): int { return $x; }', 'Expected Int'];
        yield 'an untested value of a union has no arithmetic' => [$unknown, '#[Ensures(\'true\')] function f(int|string $x): int { return $x + 1; }', 'Expected Int'];
        yield 'a test of another variable restricts nothing' => [$unknown, '#[Ensures(\'true\')] function f($x, $y): int { return is_int($y) ? $x : 0; }', 'Expected Int'];
        yield 'a changed variable loses its test' => [$unknown, '#[Ensures(\'true\')] function f($x, $y): int { if (is_int($x)) { $x = $y; return $x; } return 0; }', 'Expected Int'];
        yield 'an object may be false' => [$unknown, '#[Ensures(\'true\')] function f($x): int { return $x ? 1 : 2; }', 'Test the type first'];
        yield 'parameters named like types' => [$verified, '#[Ensures(\'$result === 1\')] function f($null, $int, $string, $array): int { return $null === null || $null !== null ? 1 : 2; }'];

        yield 'the number a string begins with is left open' => [$unknown, '#[Ensures(\'$result !== 12\')] function f(string $s): int { return (int) $s; }', 'conversions of strings'];
        yield 'equal strings convert equally' => [$verified, '#[Ensures(\'$result === (int) $s\')] function f(string $s): int { return (int) $s; }'];
        yield 'loose in_array is not modelled' => [$unknown, '#[Ensures(\'true\')] function f(int $x): bool { return in_array($x, ["1"]); }', 'loose in_array'];
        yield 'a constant the namespace may declare' => [$unknown, 'namespace App; #[\PHPVerify\Ensures(\'true\')] function f(): float { return INF; }'];

        $shape = '/** @param array{id: int, name?: string, 0: bool} $r */';
        yield 'a field of a shape' => [$verified, $shape . '#[Ensures(\'$result === $r["id"]\')] function f(array $r): int { return $r["id"]; }'];
        yield 'an optional field may be missing' => [$unknown, $shape . '#[Ensures(\'true\')] function f(array $r): string { return $r["name"]; }', 'Cannot establish operation safety'];
        yield 'an optional field with a fallback' => [$verified, $shape . '#[Ensures(\'isset($r["name"]) || $result === "none"\')] function f(array $r): string { return $r["name"] ?? "none"; }'];
        yield 'a shape has no other keys' => [$verified, $shape . '#[Ensures(\'!$result\')] function f(array $r): bool { return array_key_exists("other", $r); }'];
        yield 'a returned shape is checked' => [$unknown, '/** @return array{id: int, name: string} */ #[Ensures(\'true\')] function f(): array { return ["id" => 1]; }'];
        yield 'a returned shape with another key' => [$disproved, '/** @return array{id: int} */ #[Ensures(\'true\')] function f(): array { return ["id" => 1, "x" => 2]; }'];
        yield 'writing under an unknown key may change a field' => [$unknown, '#[Ensures(\'true\')] function f(string $k): int { $a = ["x" => 1, "y" => "s"]; $a[$k] = "q"; return $a["x"]; }', 'Expected Int'];
        yield 'documented arrays with brackets' => [$verified, '/** @param int[] $a */ #[Ensures(\'true\')] function f(array $a): int { return $a[0] ?? 1; }'];
        yield 'elements of an array without PHPDoc' => [$verified, '#[Ensures(\'$result >= 0\')] function f(array $a): int { return is_int($a["k"] ?? null) && $a["k"] > 0 ? $a["k"] : 0; }'];

        yield 'enum among cases' => [$verified, 'enum Suit { case A; case B; case C; #[Ensures(\'$result === ($this !== self::C)\')] public function isRed(): bool { return in_array($this, [self::A, self::B], true); } }'];
        yield 'class constant array of several types' => [$verified, 'final class C { const L = ["a" => 1.5, "b" => 2]; } #[Ensures(\'$result === ($k === "a" || $k === "b")\')] function f(string $k): bool { return array_key_exists($k, C::L); }'];
        yield 'isset of a class constant element' => [$verified, 'final class C { const L = ["a" => 1, "b" => 2]; } #[Ensures(\'$k !== "b" || $result === 2\')] function f(string $k): int { return isset(C::L[$k]) ? C::L[$k] : 0; }'];

        $class = 'final class Box { public $value; private ?float $rate = 1; #[Ensures(\'$this->value === null\')] public function __construct() {} ';
        yield 'a promoted property lacks a documented field' => [$unknown, 'final class Row { /** @param array{a: int} $r */ #[Ensures(\'true\')] public function __construct(/** @var array{a: int, b: int} */ private array $r) {} }', 'Cannot establish property refinement'];
        yield 'an untyped property starts as null' => [$verified, $class . '}'];
        yield 'an untyped property holds anything' => [$unknown, $class . '#[Ensures(\'true\')] public function get(): int { return $this->value; } } #[Ensures(\'true\')] function f(Box $b): int { return $b->value; }'];
        yield 'destructors may run when a value is released' => [$unknown, 'final class Log { #[Ensures(\'true\')] public function n(self $o, $x): int { $x = null; return 1; } } class Closing { function __destruct() {} }', '__destruct'];
    }
}
