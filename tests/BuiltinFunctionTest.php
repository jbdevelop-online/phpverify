<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPVerify\VerificationStatus;

require_once __DIR__ . '/ProjectTestCase.php';

/**
 * Functions of PHP that ordinary code calls: those whose results are modelled exactly give what PHP gives, and those
 * whose results are left open are neither proved to differ from PHP nor disproved where they do not.
 */
final class BuiltinFunctionTest extends ProjectTestCase
{
    /** @param list<mixed> $inputs */
    #[DataProvider('exactCalls')]
    public function testResultsAreThoseOfPhp(string $body, string $type, array $inputs, string $returns): void
    {
        $this->assertBehavesLikePhp('PHPVerify\Tests\Builtin', '', $type, $returns, $body, $inputs);
    }

    /** @return iterable<string, array{string, string, list<mixed>, string}> */
    public static function exactCalls(): iterable
    {
        $strings = ['', 'aZ', '@[`{', 'É', '5'];

        yield 'strtolower' => ['return \strtolower($x);', 'string', $strings, 'string'];
        yield 'strtoupper' => ['return \strtoupper($x);', 'string', $strings, 'string'];
        yield 'letters of literals' => ['return \strtolower("ÀB{$x}") . \strtoupper("éb");', 'string', ['', 'C'], 'string'];
        yield 'comparison without case' => ['return \strtolower($x) === "ok";', 'string', ['ok', 'OK', 'oK', 'o', 'okk'], 'bool'];
        yield 'is_numeric of strings' => ['return \is_numeric($x);', 'string', ['', '0', '-1', '+1.5', '.5', '5.', '.', '1e5', '1e', '1e+5', ' 1', "1 \n", "\0" . '1', '0x1', '1 2', '--1', "\v\f1", '٣'], 'bool'];
        yield 'is_numeric of any value' => ['return \is_numeric($x);', 'mixed', [null, true, 0, 1.5, '7', 'x', []], 'bool'];
        yield 'is_numeric of a nullable string' => ['return \is_numeric($x);', '?string', [null, '', '3'], 'bool'];
        yield 'is_numeric of int or string' => ['return \is_numeric($x);', 'int|string', [3, '3', 'b'], 'bool'];
        yield 'round of ints' => ['return \round($x) === $x * 1.0 && \round($x, 2) === $x * 1.0;', 'int', [0, -3, 7], 'bool'];
        yield 'keys of both kinds' => ['return \array_keys(["b" => $x, 4 => 2])[$x];', 'int', [0, 1], 'int|string'];
        yield 'keys of nothing' => ['return \array_keys([]) === [] && \array_values([]) === [] && $x === 1;', 'int', [0, 1], 'bool'];
    }

    /** @param list<mixed> $inputs */
    #[DataProvider('openCalls')]
    public function testResultsLeftOpenIncludeThoseOfPhp(string $call, string $type, array $inputs): void
    {
        $function = eval("return static fn ({$type} \$x): mixed => {$call};");
        $source = '<?php use PHPVerify\{Ensures, Requires};';
        foreach ($inputs as $index => $input) {
            $expected = var_export($function($input), true);
            $literal = addcslashes(var_export($input, true), "'\\");
            foreach (['is' => '===', 'not' => '!=='] as $name => $operator) {
                $source .= " #[Requires('\$x === {$literal}')] #[Ensures('\$result {$operator} " . addcslashes($expected, "'\\") . "')] function {$name}{$index}({$type} \$x): mixed { return {$call}; }";
            }
        }
        $results = $this->resultsOf(['a' => $source]);

        foreach (array_keys($inputs) as $index) {
            self::assertNotSame(VerificationStatus::Disproved, $results["is{$index}"]->status);
            self::assertNotSame(VerificationStatus::Verified, $results["not{$index}"]->status, $results["not{$index}"]->message . var_export($inputs[$index], true));
            self::assertStringNotContainsString('Unsupported', $results["is{$index}"]->message);
        }
    }

    /** @return iterable<string, array{string, string, list<mixed>}> */
    public static function openCalls(): iterable
    {
        yield 'round' => ['\round($x)', 'float', [0.5, -0.5, 1.5, 2.5, -1.4, 0.49999999999999994, -0.49999999999999994, 4503599627370495.5, 1000000000000000.5, 1e300, 0.0]];
        yield 'round to decimals' => ['\round($x, 2)', 'float', [1.005, -1.005, 5.055, 99.999, 1234567.895, 723465179895732.0, -0.001]];
        yield 'round an integer to one decimal' => ['\round($x, 1)', 'float', [723465179895732.0, 522906199806791.0, 5472351240679.0]];
        yield 'number_format' => ['\number_format($x, 2, ",", ".")', 'float', [1234.5, -0.001, 0.0]];
        yield 'number_format of an int' => ['\number_format($x)', 'int', [1234567, -1]];
        yield 'preg_match' => ['\preg_match("/^a+$/", $x)', 'string', ['aa', 'b', '']];
        yield 'preg_match failing' => ['\preg_match("/a/u", $x)', 'string', ["\xff"]];
        yield 'strtotime' => ['\strtotime($x)', 'string', ['2024-01-01 UTC', 'no date']];
        yield 'date' => ['\date("Y", $x)', 'int', [0, 1700000000]];
        yield 'date without a letter' => ['\date("", $x)', 'int', [0]];
    }

    #[DataProvider('statuses')]
    public function testStatus(VerificationStatus $status, string $source, string $message = ''): void
    {
        $result = $this->resultsOf(['a' => "<?php use PHPVerify\\{Ensures, Requires}; {$source}"])['f'];

        self::assertSame($status, $result->status, $result->message);
        self::assertStringContainsString($message, $result->message);
    }

    /** @return iterable<string, array{0: VerificationStatus, 1: string, 2?: string}> */
    public static function statuses(): iterable
    {
        $verified = VerificationStatus::Verified;
        $unknown = VerificationStatus::Unknown;

        yield 'the same call gives the same string' => [$verified, '#[Ensures(\'$result === \strtolower($s)\')] function f(string $s): string { return \strtolower($s); }'];
        yield 'letters keep the length' => [$verified, '#[Ensures(\'\strlen($result) === \strlen($s)\')] function f(string $s): string { return \strtoupper($s); }'];
        yield 'a rounded amount stays within whole bounds' => [$verified, '#[Requires(\'$x >= 0.0 && $x <= 100.0\')] #[Ensures(\'$result >= 0.0 && $result <= 100.0\')] function f(float $x): float { return \round($x, 2); }'];
        yield 'a rounded amount keeps its sign' => [$verified, '#[Requires(\'$x >= 0.0\')] #[Ensures(\'$result >= 0.0\')] function f(float $x): float { return \round($x, 2); }'];
        yield 'a large amount may leave whole bounds' => [$unknown, '#[Requires(\'$x >= 0.0 && $x <= 723465179895732.0\')] #[Ensures(\'$result <= 723465179895732.0\')] function f(float $x): float { return \round($x, 1); }', 'only partly modelled'];
        yield 'halves are rounded away from zero' => [$verified, '#[Requires(\'$x === 2.5\')] #[Ensures(\'$result === 3.0\')] function f(float $x): float { return \round($x); }'];
        yield 'a number just below a half depends on the version' => [$unknown, '#[Requires(\'$x === 0.49999999999999994\')] #[Ensures(\'$result === 0.0\')] function f(float $x): float { return \round($x); }'];
        yield 'some versions do not round large numbers' => [$unknown, '#[Requires(\'$x === 1000000000000000.5\')] #[Ensures(\'$result === 1000000000000001.0\')] function f(float $x): float { return \round($x); }'];
        yield 'a formatted number is not empty' => [$verified, '#[Ensures(\'$result !== ""\')] function f(float $x): string { return \number_format($x, 2); }'];
        yield 'a match is 1, 0 or false' => [$verified, '#[Ensures(\'true\')] function f(string $s): bool { return \preg_match("/a/", $s) === 1; }'];
        yield 'a match may be false' => [$unknown, '#[Ensures(\'$result === 0 || $result === 1\')] function f(string $s): int|false { return \preg_match("/a/", $s); }'];
        yield 'keys form a list' => [$verified, '/** @param array<string, int> $a @return list<string|int> */ #[Ensures(\'\count($result) === \count($a)\')] function f(array $a): array { return \array_keys($a); }'];
        yield 'values form a list' => [$verified, '/** @param array<string, int> $a @return list<int> */ #[Ensures(\'\count($result) === \count($a)\')] function f(array $a): array { return \array_values($a); }'];
        yield 'keys and values in order' => [$verified, '#[Ensures(\'$result\')] function f(int $x): bool { $a = ["b" => $x, 4 => 2, "7" => $x]; unset($a["b"]); return \array_keys($a) === [4, 7] && \array_values($a) === [2, $x]; }'];
        yield 'values are numbered anew' => [$verified, '#[Ensures(\'$result\')] function f(int $x): bool { $a = \array_values([9 => $x]); $a[] = 5; return $a === [$x, 5] && \count(\array_keys($a)) === 2; }'];
        yield 'values do not keep their keys' => [$unknown, '#[Ensures(\'$result\')] function f(int $x): bool { return isset(\array_values([9 => $x])[9]); }'];
        yield 'values of what may be no array' => [$unknown, '#[Ensures(\'true\')] function f(?array $a): array { return \array_values($a); }', 'array_values()'];
        yield 'a year is not empty' => [$verified, '#[Ensures(\'$result !== ""\')] function f(): string { return \date("Y-m-d"); }'];
        yield 'a date without letters may be empty' => [$unknown, '#[Ensures(\'$result !== ""\')] function f(string $format): string { return \date($format); }'];
        yield 'the clock moves between calls' => [$unknown, '#[Ensures(\'$result === 0\')] function f(): int { $start = \time(); $end = \time(); return $end === $start ? 0 : 1; }'];
        yield 'a date is tested before it is used' => [$verified, '#[Ensures(\'true\')] function f(string $s): int { $t = \strtotime($s); return $t === false ? 0 : $t; }'];
        yield 'a date that may be missing' => [$unknown, '#[Ensures(\'true\')] function f(string $s): int { return \strtotime($s); }'];
        yield 'contracts do not depend on the clock' => [$unknown, '#[Ensures(\'$result === \time()\')] function f(): int { return \time(); }', 'Unsupported call to time() in a contract: its result depends on when it is called.'];
        yield 'pattern that is no literal' => [$unknown, '#[Ensures(\'true\')] function f(string $p): bool { return \preg_match($p, "a") === 1; }', 'the pattern must be a literal that PHP accepts'];
        yield 'pattern PHP rejects' => [$unknown, '#[Ensures(\'true\')] function f(string $s): bool { return \preg_match("/(/", $s) === 1; }', 'the pattern must be a literal that PHP accepts'];
        yield 'groups are received by reference' => [$unknown, '#[Ensures(\'true\')] function f(string $s): bool { return \preg_match("/a/", $s, $m) === 1 && $m !== []; }', 'Unsupported call to preg_match(): it receives argument 3 by reference.'];
        yield 'decimals that are not known' => [$unknown, '#[Ensures(\'true\')] function f(float $x, int $p): float { return \round($x, $p); }', 'must be a literal that is not negative'];
        yield 'negative decimals' => [$unknown, '#[Ensures(\'true\')] function f(float $x): float { return \round($x, -2); }', 'must be a literal that is not negative'];
        yield 'a float that may be null' => [$unknown, '#[Ensures(\'true\')] function f(?float $x): float { return \round($x) + $x * 2.0; }', 'Expected int or float, got ?float: no test before this excludes null.'];
    }
}
