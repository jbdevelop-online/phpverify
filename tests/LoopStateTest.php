<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPVerify\VerificationStatus;

require_once __DIR__ . '/ProjectTestCase.php';

/**
 * What loops without annotations are known to keep: types that admit every value a variable takes, and lists that
 * iterations only append to; and lists as targets of foreach.
 */
final class LoopStateTest extends ProjectTestCase
{
    #[DataProvider('statuses')]
    public function testStatus(VerificationStatus $status, string $source, string $message = ''): void
    {
        $result = $this->resultsOf(['a' => "<?php use PHPVerify\\{Ensures, Requires, Throws}; {$source}"])['f'];

        self::assertSame($status, $result->status, $result->message);
        self::assertStringContainsString($message, $result->message);
    }

    /** @return iterable<string, array{0: VerificationStatus, 1: string, 2?: string}> */
    public static function statuses(): iterable
    {
        $verified = VerificationStatus::Verified;
        $unknown = VerificationStatus::Unknown;
        $over = static fn (string $body, string $returns = 'array', string $ensures = 'true', string $doc = ''): string => "/** @param list<int> \$a {$doc} */ #[Ensures('{$ensures}')] function f(array \$a): {$returns} { {$body} }";
        $list = '@return list<string>';

        yield 'list of strings' => [$verified, $over('$p = []; foreach ($a as $v) { $p[] = "x"; } return $p;', doc: $list)];
        yield 'list appended to more than once' => [$verified, $over('$p = ["a"]; foreach ($a as $v) { $p[] = "x"; if ($v > 0) { $p[] = "y"; } } $p[] = "z"; return $p;', doc: $list)];
        yield 'list built by nested loops' => [$verified, $over('$p = []; foreach ($a as $v) { foreach ($a as $w) { if ($v < $w) { $p[] = "x"; } } } return $p;', doc: $list)];
        yield 'list does not shrink' => [$verified, $over('$p = [1, 2]; foreach ($a as $v) { $p[] = $v; } return $p;', ensures: '\count($result) >= 2')];
        yield 'given list may have the greatest length' => [$unknown, $over('foreach ($a as $v) { $a[] = $v; } return $a;', doc: '@return list<int>')];
        yield 'list in a while loop' => [$verified, '/** @return list<int> */ #[Ensures(\'true\')] function f(int $n): array { $p = []; $i = 0; /** @variant $n - $i @invariant true */ while ($i < $n) { $p[] = $i; $i++; } return $p; }'];
        yield 'reading while appending' => [$verified, $over('$p = []; foreach ($a as $v) { if (\count($p) > 3) { return $p; } $p[] = "x"; } return $p;', doc: $list)];
        yield 'list left by an exception' => [$verified, '/** @param list<int> $a @return list<int> */ #[Ensures(\'true\')] #[Throws(\DomainException::class)] function f(array $a): array { $p = []; foreach ($a as $v) { if ($v < 0) { throw new \DomainException(); } $p[] = $v; } return $p; }'];

        yield 'array written under other keys is no list' => [$unknown, $over('$p = []; foreach ($a as $v) { $p[$v] = "x"; } return $p;', doc: $list)];
        yield 'array written under another key once' => [$unknown, $over('$p = []; foreach ($a as $v) { $p[] = "x"; if ($v === 5) { $p[9] = "y"; } } return $p;', doc: $list)];
        yield 'list that loses an element' => [$unknown, $over('$p = []; foreach ($a as $v) { $p[] = "x"; unset($p[0]); } return $p;', doc: $list)];
        yield 'list replaced in an iteration' => [$unknown, $over('$p = []; foreach ($a as $v) { $p[] = "x"; $p = [3 => "y"]; } return $p;', doc: $list)];
        yield 'list replaced by the loop over it' => [$unknown, $over('$p = []; foreach ([[2 => "x"]] as $p) { $p[] = "y"; } return $p;', doc: $list)];
        yield 'list replaced by a list target' => [$unknown, $over('$p = []; foreach ([[[2 => "x"], 1]] as [$p, $q]) { $p[] = "y"; } return $p;', doc: $list)];
        yield 'elements changed in an inner loop' => [$unknown, $over('$p = []; foreach ($a as $v) { $p[] = "x"; foreach ($a as $w) { $p[$w] = "y"; } } return $p;', doc: $list)];
        yield 'array that was no list before' => [$unknown, $over('$p = [3 => "a"]; foreach ($a as $v) { $p[] = "x"; } return $p;', doc: $list)];
        yield 'given array may have used its last key' => [$unknown, '/** @param array<int> $p @param list<int> $a */ #[Ensures(\'true\')] function f(array $p, array $a): array { foreach ($a as $v) { $p[] = $v; } return $p; }', 'Cannot establish operation safety'];
        yield 'list may stay empty' => [$unknown, $over('$p = []; foreach ($a as $v) { $p[] = "x"; } return $p;', ensures: '$result !== []')];
        yield 'list may grow' => [$unknown, $over('$p = []; foreach ($a as $v) { $p[] = "x"; } return $p;', ensures: '$result === []')];

        yield 'last element or null' => [$verified, $over('$last = null; foreach ($a as $v) { $last = $v; } return $last;', '?int')];
        yield 'greatest element' => [$verified, $over('$max = null; foreach ($a as $v) { if ($max === null || $v > $max) { $max = $v; } } return $max;', '?int')];
        yield 'null does not disappear' => [$unknown, $over('$last = null; foreach ($a as $v) { $last = $v; } return $last;', 'int'), 'no test before this excludes null'];
        yield 'value of either type' => [$verified, $over('$x = 1; foreach ($a as $v) { $x = "b"; } return \is_string($x) ? $x : "c";', 'string')];
        yield 'several variables' => [$verified, $over('$x = null; $y = []; $z = 0; foreach ($a as $v) { $x = $v; $y[] = $v; $z = 1.5; } return $x;', '?int')];
        yield 'type needed only after another iteration' => [$verified, $over('$x = 1; $y = 1; foreach ($a as $v) { $y = $x; $x = null; } return $y;', '?int')];
        yield 'violation before a wider type is needed' => [VerificationStatus::Unknown, $over('$n = 0; $x = null; foreach ($a as $v) { $n = \intdiv(1, $v); $x = $v; } return $x;', '?int'), 'Cannot establish operation safety'];
        yield 'arrays nested without end' => [$unknown, $over('$r = []; foreach ($a as $v) { $r = [$r]; } return $r;'), 'Unsupported loop: $r changes from'];
        yield 'jump out of an outer loop' => [$verified, $over('$x = null; foreach ($a as $v) { foreach ($a as $w) { $x = $w; if ($w > 0) { continue 2; } if ($w < 0) { break 2; } } } return $x;', '?int')];
        yield 'return from a loop explored again' => [$unknown, $over('$x = null; foreach ($a as $v) { if ($x !== null) { return 5; } $x = $v; } return 1;', 'int', '$result === 1')];

        $pairs = static fn (string $type, string $body, string $returns = 'int', string $ensures = 'true'): string => "/** @param list<{$type}> \$a */ #[Ensures('{$ensures}')] function f(array \$a): {$returns} { \$r = 0; {$body} return \$r; }";
        yield 'pairs' => [$verified, $pairs('array{int, int}', '/** @invariant $r >= 0 */ foreach ($a as [$x, $y]) { if ($x === $y) { $r = 1; } }', ensures: '$result >= 0')];
        yield 'fields by name' => [$verified, $pairs('array{id: int, name: string}', '$n = ""; foreach ($a as $k => ["name" => $n, "id" => $i]) { $r = $i; }')];
        yield 'some elements of a list in a list' => [$verified, $pairs('array{int, array{string, int}}', 'foreach ($a as [, [, $x]]) { $r = $x; }')];
        yield 'values of the elements' => [$verified, '#[Ensures(\'$result === 7\')] function f(): int { $r = 7; /** @invariant $r === 7 */ foreach ([[3, 4]] as [$x, $y]) { $r = $x + $y; } return $r; }'];
        yield 'element that may be missing' => [$unknown, $pairs('list<int>', 'foreach ($a as [$x]) { $r = $x; }'), 'Cannot establish operation safety'];
        yield 'optional field' => [$unknown, $pairs('array{id: int, n?: int}', 'foreach ($a as ["n" => $x]) { $r = $x; }'), 'Cannot establish operation safety'];
        yield 'elements of a string' => [$unknown, $pairs('string', 'foreach ($a as [$x]) { $r = 1; }'), 'a list takes values from arrays'];
        yield 'variable given twice' => [$unknown, $pairs('array{int, int}', 'foreach ($a as [$x, $x]) { $r = $x; }'), 'Unsupported statement'];
        yield 'key that is no literal' => [$unknown, $pairs('array{int, int}', 'foreach ($a as [$r => $x]) { $r = $x; }'), 'Unsupported statement'];
        yield 'element assigned to a property' => [$unknown, 'final class P { public int $n = 0; } /** @param list<array{int}> $a */ #[Ensures(\'true\')] function f(array $a, P $p): int { foreach ($a as [$p->n]) {} return 1; }', 'Unsupported statement'];
    }

    public function testATrueReturnTypeIsTheValueTrue(): void
    {
        $results = $this->resultsOf(['a' => <<<'PHP'
            <?php use PHPVerify\Ensures;
            #[Ensures('$n > 0 || $result !== true')] function either(int $n): true|string { if ($n > 0) { return true; } return 'no'; }
            #[Ensures('$result')] function always(): true { return true; }
            #[Ensures('$result === false')] function never(): false { return false; }
            #[Ensures('true')] function perhaps(int $n): true { return $n > 0; }
            #[Ensures('$n > 0 || $result === null')] function orNull(int $n): ?true { if ($n > 0) { return true; } return null; }
            #[Ensures('$v !== true || $result === 1')] function given(true|string $v): int { return $v === true ? 1 : \strlen($v); }
            #[Ensures('$result === 1')] function wrong(true|string $v): int { return $v === true ? 1 : \strlen($v); }
            #[Ensures('true')] function position(string $s): int { $at = \strpos($s, 'a'); return $at === false ? 0 : $at; }
            #[Ensures('true')] function both(true|int $a, false|int $b, bool $c): true|int { return $c ? $a : $b; }
            #[Ensures('$result === ($c ? $a : $b)')] function wider(true|int $a, false|int $b, bool $c): bool|int { return $c ? $a : $b; }
            PHP]);

        self::assertSame(
            ['either' => 'verified', 'always' => 'verified', 'never' => 'verified', 'perhaps' => 'unknown', 'orNull' => 'verified', 'given' => 'verified', 'wrong' => 'disproved', 'position' => 'verified', 'both' => 'unknown', 'wider' => 'verified'],
            array_map(static fn ($result): string => $result->status->value, $results),
        );
    }
}
