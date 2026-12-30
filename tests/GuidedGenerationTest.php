<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPVerify\Generation\Data\OutcomeCoverageData;
use PHPVerify\Generation\Enum\CoverageEnum;

require_once __DIR__ . '/GeneratedTestsTestCase.php';

/**
 * Outcomes that need particular states or related arguments, and the faults only tests of these outcomes find.
 */
final class GuidedGenerationTest extends GeneratedTestsTestCase
{
    private const string BATCH = <<<'PHP'
        #[Invariant('$this->bytes >= 0 && $this->bytes <= self::CAPACITY')]
        final class Batch {
            const CAPACITY = %d;
            private int $bytes = 0;
            private bool $empty = true;
            #[Requires('$size >= 1 && $size <= self::CAPACITY')] #[Modifies('$this->bytes')] #[Modifies('$this->empty')]
            #[Ensures('$result === (\PHPVerify\old($this->empty) || $size <= self::CAPACITY - \PHPVerify\old($this->bytes))')]
            #[Ensures('$result ? $this->bytes === (\PHPVerify\old($this->empty) ? 0 : \PHPVerify\old($this->bytes)) + $size && !$this->empty : $this->bytes === \PHPVerify\old($this->bytes) && $this->empty === \PHPVerify\old($this->empty)')]
            public function admit(int $size): bool {
                if (!$this->empty && $size > self::CAPACITY - $this->bytes) { return false; }
                $this->bytes = ($this->empty ? 0 : $this->bytes) + $size;
                $this->empty = false;
                return true;
            }
        }
        PHP;

    private const string ORDER = <<<'PHP'
        enum Step { case Draft; case Sent; case Read; case Agreed; case Paid; case Closed; }
        final class Finished extends \LogicException {}
        final class Order {
            private Step $step = Step::Draft;
            #[Modifies('$this->step')]
            #[Ensures('$this->step === $result && $result === match (\PHPVerify\old($this->step)) { \Step::Draft => \Step::Sent, \Step::Sent => \Step::Read, \Step::Read => \Step::Agreed, \Step::Agreed => \Step::Paid, default => \Step::Closed }')]
            #[Throws(Finished::class, ensures: '\PHPVerify\old($this->step) === \Step::Closed && $this->step === \Step::Closed')]
            public function advance(): Step {
                $this->step = match ($this->step) { Step::Draft => Step::Sent, Step::Sent => Step::Read, Step::Read => Step::Agreed, Step::Agreed => Step::Paid, Step::Paid => Step::Closed, Step::Closed => throw new Finished() };
                return $this->step;
            }
        }
        PHP;

    private const string LOCK = <<<'PHP'
        final class Locked extends \RuntimeException {}
        #[Invariant('$this->tries >= 0 && $this->tries <= self::MAX')]
        final class Lock {
            const MAX = 7;
            const WARNING = 5;
            private int $tries = 0;
            #[Modifies('$this->tries')] #[Ensures('$this->tries === \PHPVerify\old($this->tries) + 1 && \PHPVerify\old($this->tries) < self::MAX')]
            #[Throws(Locked::class, ensures: '\PHPVerify\old($this->tries) === self::MAX && $this->tries === self::MAX')]
            public function fail(): void { if ($this->tries >= self::MAX) { throw new Locked(); } $this->tries = $this->tries + 1; }
            #[Modifies('$this->tries')] #[Ensures('$this->tries === 0')]
            public function reset(): void { $this->tries = 0; }
            #[Ensures('$result === ($this->tries >= self::WARNING)')]
            public function warns(): bool { return $this->tries >= self::WARNING; }
        }
        PHP;

    /**
     * @param array<string, string> $deviations Faults by the code they replace.
     * @param list<string> $unresolved Outcomes no input can have, though the invariants do not exclude them.
     */
    #[DataProvider('faults')]
    public function testGeneratedTestsFindTheFaults(string $source, array $deviations, array $unresolved = []): void
    {
        $found = [];
        foreach ($this->assertMeaningful($source, $deviations) as $plan) {
            array_push($found, ...array_filter($plan->outcomes, static fn (OutcomeCoverageData $outcome): bool => $outcome->coverage === CoverageEnum::Unresolved));
        }

        self::assertSame($unresolved, array_column($found, 'outcome'));
    }

    /** @return iterable<string, array{string, array<string, string>}> */
    public static function faults(): iterable
    {
        foreach ([5, 100, 5000, 786432] as $capacity) {
            yield "capacity of {$capacity}" => [sprintf(self::BATCH, $capacity), ['$size > self::CAPACITY - $this->bytes) {' => '$size >= self::CAPACITY - $this->bytes) {', '$size > self::CAPACITY - $this->bytes) { return false; }' => '$size > self::CAPACITY) { return false; }'], ['operand 1 making condition 1 false, decided by one operand alone']];
        }
        yield 'late steps of a workflow' => [self::ORDER, ['Step::Agreed => Step::Paid, Step::Paid' => 'Step::Agreed => Step::Closed, Step::Paid', 'Step::Paid => Step::Closed, Step::Closed => throw' => 'Step::Paid => Step::Draft, Step::Closed => throw', 'Step::Closed => throw new Finished()' => 'Step::Closed => Step::Closed']];
        yield 'counter with a warning and a limit' => [self::LOCK, ['>= self::MAX) {' => '> self::MAX) {', 'return $this->tries >= self::WARNING' => 'return $this->tries > self::WARNING', '{ $this->tries = 0; }' => '{ }']];

        $rate = "/** @param array<%s> \$rates */ #[Ensures('\$result === (\$rates[\$code] ?? \$default)')] function rate(array \$rates, %s \$code, int \$default): int { return \$rates[\$code] ?? \$default; }";
        yield 'string key that exists or not' => [sprintf($rate, 'string, int', 'string'), ['return $rates[$code] ?? $default' => 'return $default', '?? $default;' => '?? 0;']];
        yield 'int key that exists or not' => [sprintf($rate, 'int, int', 'int'), ['return $rates[$code] ?? $default' => 'return $default', '?? $default;' => '?? 0;']];
        yield 'existing key' => ['/** @param array<string, int> $rates */ #[Ensures(\'$result === \array_key_exists($code, $rates)\')] function known(array $rates, string $code): bool { return array_key_exists($code, $rates); }', ['return array_key_exists($code, $rates)' => 'return false']];
        yield 'number of elements' => ['/** @param list<int> $l */ #[Ensures(\'$result === (\count($l) > 12)\')] function many(array $l): bool { return count($l) > 12; }', ['return count($l) > 12' => 'return count($l) >= 12', 'return count' => 'return false && count']];
        yield 'strings built from each other' => ['#[Ensures(\'$result === ($a === "x" . $b . "y")\')] function wraps(string $a, string $b): bool { return $a === "x" . $b . "y"; }', ['return $a === "x" . $b . "y"' => 'return false']];
        yield 'int or string' => ['#[Ensures(\'$result === ($v === 4711 || $v === "q7")\')] function known(int|string|null $v): bool { return $v === 4711 || $v === "q7"; }', ['return $v === 4711 ||' => 'return', '|| $v === "q7"; }' => '; }']];
    }

    public function testStatesBeyondTheLimitAreUnresolvedAndNamed(): void
    {
        $plans = $this->plansOf(str_replace(['MAX = 7', 'WARNING = 5'], ['MAX = 9999', 'WARNING = 9000'], self::LOCK));
        $outcomes = array_column($plans['Lock::fail']->outcomes, 'coverage', 'outcome');

        self::assertSame(CoverageEnum::Unresolved, $outcomes['exceptional path 1']);
        self::assertStringContainsString('No object allowing the exceptional path 1 was found with up to 12 method calls.', implode("\n", $plans['Lock::fail']->notes));
    }

    public function testImpossibleOutcomesAreUnreachable(): void
    {
        $plan = $this->plansOf('#[Requires(\'$x > 5\')] #[Ensures(\'$result === 2\')] function f(int $x): int { return match (true) { $x < 3 => 1, default => 2 }; }')['f'];

        self::assertContains(CoverageEnum::Unreachable, array_column($plan->outcomes, 'coverage'));
        self::assertNotContains(CoverageEnum::Unresolved, array_column($plan->outcomes, 'coverage'));
    }

    public function testOutcomesAfterCallsAreCoveredWhereNoOtherIsPossible(): void
    {
        $plan = $this->plansOf('#[Ensures(\'$result >= $x && $result >= 0\')] function up(int $x): int { return $x < 0 ? 0 : $x; } #[Ensures(\'$x > 5 ? $result === 1 : $result === 1 || $result === 2\')] function f(int $x): int { if (up($x) > 5) { return 1; } return 2; }')['f'];

        self::assertSame([CoverageEnum::Covered, CoverageEnum::Unresolved], array_column($plan->outcomes, 'coverage'));
    }
}
