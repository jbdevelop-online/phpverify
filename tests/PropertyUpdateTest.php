<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPVerify\VerificationStatus;

require_once __DIR__ . '/ProjectTestCase.php';

/**
 * Compound assignments, increments and null-coalescing assignments of properties.
 */
final class PropertyUpdateTest extends ProjectTestCase
{
    private const string CLASSES = 'final class Cell { public int $n = 0; public string $s = \'a\'; public ?int $o = null; public bool $b = true; } final class Holder { public readonly Cell $cell; public readonly int $r; #[\PHPVerify\Ensures(\'$this->cell === $cell && $this->r === 1\')] public function __construct(Cell $cell) { $this->cell = $cell; $this->r = 1; } }';

    #[DataProvider('updates')]
    public function testUpdatesBehaveAsInPhp(string $type, string $body): void
    {
        $namespace = 'PHPVerify\Tests\Update' . bin2hex(random_bytes(6));
        eval("namespace {$namespace}; " . self::CLASSES);
        $this->assertBehavesLikePhp($namespace, self::CLASSES, 'int', $type, "\$c = new Cell(); {$body}", [-3, 0, 4]);
    }

    /** @return iterable<string, array{string, string}> */
    public static function updates(): iterable
    {
        yield 'addition' => ['int', '$c->n = 10; $c->n += $x; return $c->n;'];
        yield 'subtraction' => ['int', '$c->n = 10; $c->n -= $x; return $c->n;'];
        yield 'multiplication' => ['int', '$c->n = 10; $c->n *= $x; return $c->n;'];
        yield 'remainder' => ['int', '$c->n = $x; $c->n %= 3; return $c->n;'];
        yield 'concatenation' => ['string', '$c->s .= $x > 0 ? "b" : "c"; $c->s .= $c->s; return $c->s;'];
        yield 'prefix increment' => ['int', '$c->n = $x; $r = $x; ++$c->n; ++$c->n; return $c->n * 10 + $r;'];
        yield 'result of a postfix decrement' => ['int', '$c->n = $x; return $c->n--;'];
        yield 'effect of a postfix decrement' => ['int', '$c->n = $x; $c->n--; return $c->n;'];
        yield 'result of a prefix decrement' => ['int', '$c->n = $x; return --$c->n;'];
        yield 'operand reading the property' => ['int', '$c->n = $x; $c->n += $c->n + 1; return $c->n;'];
        yield 'operand updating a variable' => ['int', '$i = $x; $c->n += $i++; return $c->n * 100 + $i;'];
        yield 'property through another reference' => ['int', '$d = $c; $d->n += $x; return $c->n;'];
        yield 'coalescing null' => ['int', '$c->o ??= $x; return $c->o;'];
        yield 'coalescing a value' => ['int', '$c->o = $x; $c->o ??= 9; return $c->o;'];
        yield 'coalescing twice' => ['int', '$c->o ??= $x; $c->o ??= 9; return $c->o;'];
        yield 'coalescing a variable' => ['int', '$v = $x > 0 ? $x : null; $v ??= 7; return $v;'];
        yield 'coalescing an unassigned variable' => ['int', '$v ??= $x; return $v;'];
        yield 'coalescing an element' => ['int', '$a = [1 => $x]; $a[1] ??= 7; $a[2] ??= 8; return $a[1] + $a[2];'];
    }

    #[DataProvider('unsafe')]
    public function testUpdatesPhpMayRejectNeverVerify(string $body, string $reason): void
    {
        $result = $this->resultsOf(['a' => '<?php ' . self::CLASSES . " #[\\PHPVerify\\Modifies('\$c')] #[\\PHPVerify\\Ensures('true')] function f(Cell \$c, int \$x): int { {$body} return 1; }"])['f'];

        self::assertSame(VerificationStatus::Unknown, $result->status);
        self::assertStringContainsString($reason, $result->message);
    }

    /** @return iterable<string, array{string, string}> */
    public static function unsafe(): iterable
    {
        yield 'overflow' => ['$c->n += $x;', 'operation safety'];
        yield 'overflow of an increment' => ['$c->n++;', 'operation safety'];
        yield 'readonly property' => ['$h = new Holder($c); $h->r += 1;', 'readonly'];
        yield 'null operand' => ['$c->o += 1;', '?Int'];
        yield 'effect where PHP may not evaluate it' => ['$c->o ??= $x++;', 'null-coalescing assignment'];
        yield 'reference' => ['$c->n = &$x;', 'AssignRef'];
        yield 'nested in an expression' => ['$y = 1 + $c->n++;', 'larger expression'];
        yield 'division giving a float' => ['$c->n /= 2;', 'operation safety'];
    }

    public function testAnUpdateMustBeDeclaredAsAModification(): void
    {
        $results = $this->resultsOf(['a' => "<?php final class Sum { private int \$n = 0; #[\\PHPVerify\\Requires('\$this->n < 9')] #[\\PHPVerify\\Ensures('true')] public function add(): void { \$this->n += 1; } }"]);

        self::assertNotSame(VerificationStatus::Verified, $results['Sum::add']->status);
    }

    public function testAccumulationIsToldFromReplacement(): void
    {
        $method = "#[\\PHPVerify\\Requires('\$by >= 0 && \$by <= 10 && \$this->n >= 0 && \$this->n <= 1000')] #[\\PHPVerify\\Modifies('\$this->n')] #[\\PHPVerify\\Ensures('\$this->n === \\PHPVerify\\old(\$this->n) + \$by')] public function add(int \$by): void { \$this->n %s \$by; }";
        $class = "final class %s { #[\\PHPVerify\\Ensures('\$this->n === \$n')] public function __construct(private int \$n) {} {$method} }";
        $results = $this->resultsOf(['a' => '<?php ' . sprintf($class, 'Sum', '+=') . sprintf($class, 'Last', '=')]);

        self::assertSame(VerificationStatus::Verified, $results['Sum::add']->status, $results['Sum::add']->message);
        self::assertNotSame(VerificationStatus::Verified, $results['Last::add']->status);
    }
}
