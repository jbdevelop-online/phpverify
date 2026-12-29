<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPVerify\VerificationStatus;

require_once __DIR__ . '/ProjectTestCase.php';

/**
 * Values of class constants in code, contracts, defaults and other constants.
 */
final class ClassConstantTest extends ProjectTestCase
{
    private const string CLASSES = <<<'PHP'
        interface Sized { const TOP = 7; }
        class Base { protected const LIMIT = self::RAW + 1; private const RAW = 4; public const SEEN = self::LIMIT; }
        class Child extends Base implements Sized
        {
            public const LIMIT = 9;
            const int WIDE = parent::LIMIT * 100 % 7 << 2;
            private const string TEXT = 'v' . self::LIMIT . "\"\n";
            const ?int NOTHING = null;
            const LIST = [3, 'k' => -5, self::TOP];
            const FLAG = self::LIMIT > 5 && !false;
            const Mode MODE = Mode::B;
            public static function own(): int { return self::LIMIT; }
            public static function text(): string { return self::TEXT; }
            public static function parent(): int { return parent::LIMIT; }
        }
        final class Last extends Child { const LIMIT = 11; }
        final class Large
        {
            const BY_NAME = ['k0' => 0, /* more */];
            const MIXED = [7 => 1, 'n' => [4, 5], '7' => 2, 'eight' => 3, 9, -5 => 6];
            const NEGATIVE = [-5 => 6, 7];
        }
        enum Mode: string { case A = 'a'; case B = 'b'; const DEFAULT = self::B; const self FIRST = self::A; const SIZE = 2; }
        PHP;

    /**
     * @param string $type Return type.
     * @param string $expression Expression over `$x`.
     */
    #[DataProvider('readings')]
    public function testConstantsHaveTheValuesPhpGivesThem(string $type, string $expression): void
    {
        $namespace = 'PHPVerify\Tests\Constant' . bin2hex(random_bytes(6));
        $entries = implode(', ', array_map(static fn (int $index): string => "'k{$index}' => " . $index * 3, range(1, 199)));
        $classes = str_replace('/* more */', $entries, self::CLASSES);
        eval("namespace {$namespace}; {$classes}");
        $this->assertBehavesLikePhp($namespace, $classes, 'int', $type, "return {$expression};", [0, 1]);
    }

    /** @return iterable<string, array{string, string}> */
    public static function readings(): iterable
    {
        yield 'own' => ['int', 'Child::LIMIT + $x'];
        yield 'overridden' => ['int', 'Last::LIMIT + $x'];
        yield 'of an interface' => ['int', 'Child::TOP + $x'];
        yield 'through two classes' => ['int', 'Last::TOP + $x'];
        yield 'reading a protected and a private one' => ['int', 'Child::SEEN + $x'];
        yield 'arithmetic' => ['int', 'Child::WIDE + $x'];
        yield 'null' => ['bool', '$x === 0 ? Child::NOTHING === null : false'];
        yield 'element of an array' => ['int', 'Child::LIST[\'k\'] + Child::LIST[1] + $x'];
        yield 'element of a large array' => ['int', 'Large::BY_NAME[\'k3\'] + Large::BY_NAME[\'k149\'] + $x'];
        yield 'missing element of a large array' => ['int', 'Large::BY_NAME[$x === 0 ? \'k7\' : \'none\'] ?? -1'];
        yield 'element of an array in an array' => ['int', 'Large::MIXED[\'n\'][1] + $x'];
        yield 'element under a key given again' => ['int', 'Large::MIXED[7] + $x'];
        yield 'element after a key' => ['int', 'Large::MIXED[8] + $x'];
        yield 'element after a negative key' => ['int', 'Large::NEGATIVE[-4] + $x'];
        yield 'Boolean' => ['bool', '$x === 0 ? Child::FLAG : false'];
        yield 'enum constant that is no case' => ['int', 'Mode::SIZE + $x'];
        yield 'enum case held by a class' => ['string', '$x === 0 ? Child::MODE->value : \'\''];
        yield 'alias of a case' => ['string', '$x === 0 ? Mode::DEFAULT->value : Mode::FIRST->value'];
    }

    public function testConstantsAreReadInTheClassWhoseCodeNamesThem(): void
    {
        $source = '<?php namespace N; ' . str_replace(
            ['public static function own', 'public static function text', 'public static function parent'],
            ["#[\\PHPVerify\\Ensures('\$result === 9')] public static function own", "#[\\PHPVerify\\Ensures('\$result === \"v9\\\"\\n\"')] public static function text", "#[\\PHPVerify\\Ensures('\$result === 5')] public static function parent"],
            self::CLASSES,
        );
        $results = $this->resultsOf(['a' => $source]);

        foreach (['own', 'text', 'parent'] as $method) {
            self::assertSame(VerificationStatus::Verified, $results["N\\Child::{$method}"]->status, $results["N\\Child::{$method}"]->message);
        }
    }

    public function testDefaultsReadPrivateConstantsOfTheirClassWhereverTheyApply(): void
    {
        $results = $this->resultsOf([
            'a' => "<?php namespace N; final class Start { private const FIRST = 5; private int \$n = self::FIRST; #[\\PHPVerify\\Ensures('\$result === \$this->n')] public function n(): int { return \$this->n; } #[\\PHPVerify\\Ensures('\$result === \$n')] public static function same(int \$n = self::FIRST): int { return \$n; } }",
            'b' => "<?php namespace M; use N\\Start; #[\\PHPVerify\\Ensures('\$result === 10')] function both(): int { return Start::same() + (new Start())->n(); } #[\\PHPVerify\\Ensures('\$result === 11')] function wrong(): int { return Start::same() + (new Start())->n(); }",
        ]);

        self::assertSame(VerificationStatus::Verified, $results['M\both']->status, $results['M\both']->message);
        self::assertNotSame(VerificationStatus::Verified, $results['M\wrong']->status);
    }

    public function testContractsNameConstantsOfAnyVisibility(): void
    {
        $source = '<?php namespace N; final class Limits { private const MAX = 3; '
            . "#[\\PHPVerify\\Ensures('\$result === (\$n <= \\N\\Limits::MAX)')] public static function fits(int \$n): bool { return \$n <= self::MAX; } "
            . "#[\\PHPVerify\\Ensures('\$result === (\$n <= \\N\\Limits::MAX)')] public static function wrong(int \$n): bool { return \$n < self::MAX; } }";
        $results = $this->resultsOf(['a' => $source]);

        self::assertSame(VerificationStatus::Verified, $results['N\Limits::fits']->status, $results['N\Limits::fits']->message);
        self::assertSame(VerificationStatus::Disproved, $results['N\Limits::wrong']->status);
    }

    #[DataProvider('uncertain')]
    public function testConstantsWithoutACertainValueNeverVerify(string $declarations, string $expression, string $reason): void
    {
        $result = $this->resultsOf(['a' => "<?php namespace N; {$declarations} #[\\PHPVerify\\Ensures('true')] function f(): int { return {$expression}; }"])['N\f'];

        self::assertSame(VerificationStatus::Unknown, $result->status);
        self::assertStringContainsString($reason, $result->message);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function uncertain(): iterable
    {
        yield 'class outside the source' => ['', '\Vendor\Limits::MAX', 'not declared in the analysed source'];
        yield 'ancestor outside the source' => ['class A extends \Vendor\Base {}', 'A::MAX', 'vendor\base is not declared'];
        yield 'trait' => ['trait T { const MAX = 1; } final class A { use T; }', 'A::MAX', 'a trait may declare it'];
        yield 'missing' => ['final class A {}', 'A::MAX', 'does not declare it'];
        yield 'class declared twice' => ['final class A { const MAX = 1; } final class A { const MAX = 2; }', 'A::MAX', 'declared more than once'];
        yield 'private' => ['final class A { private const MAX = 1; }', 'A::MAX', 'not visible'];
        yield 'protected' => ['class A { protected const MAX = 1; }', 'A::MAX', 'not visible'];
        yield 'private one of the parent' => ['class B { private const MAX = 1; } final class A extends B {}', 'A::MAX', 'does not declare it'];
        yield 'cycle' => ['final class A { const MAX = self::MIN; const MIN = self::MAX; }', 'A::MAX', 'refers to itself'];
        yield 'overflow gives a float' => ['final class A { const MAX = 9223372036854775807 + 1; }', 'A::MAX', 'Expected Int, got float'];
        yield 'division giving a float' => ['final class A { const MAX = 7 / 2; }', 'A::MAX', 'Expected Int, got float'];
        yield 'division by zero' => ['final class A { const MAX = 7 % 0; }', 'A::MAX', 'not a supported constant expression'];
        yield 'global constant' => ['final class A { const MAX = \PHP_INT_SIZE; }', 'A::MAX', 'not a supported constant expression'];
        yield 'type converting the value' => ['final class A { const float MAX = 1; }', 'A::MAX', 'does not certainly have the declared type'];
        yield 'type rejecting the value' => ['final class A { const string MAX = self::MIN; const MIN = 1; }', 'A::MAX', 'does not certainly have the declared type'];
        yield 'class name' => ['final class A {}', '\strlen(A::class)', 'Expr_ClassConstFetch'];
    }

    public function testLateBoundConstantsAreCertainOnlyInFinalClasses(): void
    {
        $class = "{ const MAX = 3; #[\\PHPVerify\\Ensures('\$result === 3')] public static function max(): int { return static::MAX; } }";
        $results = $this->resultsOf(['a' => "<?php final class Closed {$class} class Open {$class}"]);

        self::assertSame(VerificationStatus::Verified, $results['Closed::max']->status, $results['Closed::max']->message);
        self::assertSame(VerificationStatus::Unknown, $results['Open::max']->status);
    }
}
