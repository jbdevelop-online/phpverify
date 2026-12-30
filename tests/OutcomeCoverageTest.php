<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Smt\SmtTerm;
use PHPVerify\Generation\Data\OutcomeCoverageData;
use PHPVerify\Generation\Data\TestCaseData;
use PHPVerify\Generation\Data\TestPlanData;
use PHPVerify\Generation\Policy\GenerationLimitsPolicy;

require_once __DIR__ . '/GeneratedTestsTestCase.php';

/**
 * Outcomes of expressions without effects, and the inputs at which they and the outcomes of methods change.
 */
final class OutcomeCoverageTest extends GeneratedTestsTestCase
{
    private const string AVAILABILITY = <<<'PHP'
        enum Availability { case Ready; case Conflict; case TooLarge; }
        #[Ensures('($result === \Availability::Conflict) === ($current === null || $current !== $requested)')]
        #[Ensures('($result === \Availability::Ready) === ($current === $requested && $size <= $limit)')]
        function availability(?string $current, string $requested, int $size, int $limit): Availability
        {
            return match (true) { $current !== $requested => Availability::Conflict, $size > $limit => Availability::TooLarge, default => Availability::Ready };
        }
        PHP;

    private const string PAGE = <<<'PHP'
        #[\PHPVerify\Invariant('$this->capacity >= 0 && $this->bytes >= 0 && ($this->bytes === 0 || !$this->empty)')]
        final class Page
        {
            private int $bytes = 0;
            private bool $empty = true;
            #[Requires('$capacity >= 0')]
            #[Ensures('$this->capacity === $capacity && $this->bytes === 0 && $this->empty')]
            public function __construct(private readonly int $capacity) {}
            #[Requires('$size >= 0')]
            #[Modifies('$this->bytes')]
            #[Modifies('$this->empty')]
            #[Ensures('$result === (\PHPVerify\old($this->empty) || $size <= $this->capacity - \PHPVerify\old($this->bytes))')]
            #[Ensures('$this->bytes === \PHPVerify\old($this->bytes) + ($result ? $size : 0) && $this->empty === (\PHPVerify\old($this->empty) && !$result)')]
            public function admit(int $size): bool
            {
                if (!$this->empty && $size > $this->capacity - $this->bytes) { return false; }
                $this->bytes += $size;
                $this->empty = false;
                return true;
            }
        }
        PHP;

    /**
     * @param array<string, string> $expected Coverage by outcome.
     */
    #[DataProvider('expressions')]
    public function testOutcomesOfExpressionsAreToldApart(string $source, array $expected): void
    {
        self::assertSame($expected, self::coverage($this->plansOf($source)['f']));
    }

    /** @return iterable<string, array{string, array<string, string>}> */
    public static function expressions(): iterable
    {
        $f = static fn (string $signature, string $value, string $requires = 'true'): string => "enum Suit { case Hearts; case Spades; } #[Requires('{$requires}')] #[Ensures('\$result === (" . str_replace('Suit', '\Suit', $value) . ")')] function f{$signature} { return {$value}; }";

        yield 'one result' => [$f('(int $x): int', '$x'), ['return path 1' => 'covered']];
        yield 'ternary' => [$f('(int $x): int', '$x > 5 ? 1 : $x'), ['return path 1, branch 1' => 'covered', 'return path 1, branch 2' => 'covered']];
        yield 'match over an enum' => ["enum Suit { case Hearts; case Spades; } #[Ensures('\$result === (\$s === \\Suit::Hearts ? 1 : 2)')] function f(Suit \$s): int { return match (\$s) { Suit::Hearts => 1, Suit::Spades => 2 }; }", ['return path 1' => 'covered', 'return path 2' => 'covered', 'exceptional path 1' => 'unreachable']];
        yield 'enum value' => [$f('(Suit $s): Suit', '$s'), ['return path 1, Hearts' => 'covered', 'return path 1, Spades' => 'covered']];
        yield 'nullable value' => [$f('(?int $x): ?int', '$x'), ['return path 1, null' => 'covered', 'return path 1, not null' => 'covered']];
        yield 'nullable enum' => [$f('(?Suit $s): ?Suit', '$s'), ['return path 1, null' => 'covered', 'return path 1, Hearts' => 'covered', 'return path 1, Spades' => 'covered']];
        yield 'operands of a disjunction' => [$f('(int $x, int $y): bool', '$x > 5 || $y > 5'), ['return path 1, true' => 'covered', 'return path 1, true (2)' => 'covered', 'return path 1, false' => 'covered']];
        yield 'operands of a conjunction' => [$f('(int $x, bool $y): bool', '$x > 5 && $y'), ['return path 1, true' => 'covered', 'return path 1, false' => 'covered', 'return path 1, false (2)' => 'covered']];
        yield 'result no input has' => [$f('(int $x): bool', '$x > 5 || $x < 7'), ['return path 1, true' => 'covered', 'return path 1, true (2)' => 'covered', 'return path 1, false' => 'unreachable']];
        yield 'branch the precondition excludes' => [$f('(int $x): int', '$x > 5 ? 1 : 2', '$x > 9'), ['return path 1, branch 1' => 'covered', 'return path 1, branch 2' => 'unreachable']];
        yield 'result no candidate has' => [$f('(string $s): bool', '$s . "!" === "zebra!"'), ['return path 1, true' => 'covered', 'return path 1, false' => 'covered']];
    }

    public function testEveryOutcomeOfAMatchIsTested(): void
    {
        $plan = $this->assertMeaningful(self::AVAILABILITY, [
            '$size > $limit' => '$size >= $limit',
            'default => Availability::Ready' => 'default => Availability::TooLarge',
            '=> Availability::TooLarge,' => '=> Availability::Conflict,',
        ])['availability'];

        self::assertSame(['return path 1, Conflict' => 'covered', 'return path 1, TooLarge' => 'covered', 'return path 1, Ready' => 'covered', 'operand 1 making condition 1 true' => 'unreachable', 'operand 2 making condition 1 true' => 'covered'], self::coverage($plan));
    }

    public function testStateBuiltUpByCallsIsToldFromReplacedState(): void
    {
        $this->assertMeaningful(self::PAGE, ['$this->bytes += $size' => '$this->bytes = $size', '$size > $this->capacity' => '$size >= $this->capacity']);
    }

    /**
     * @param string $source Class `Tray` that accepts any first item.
     */
    #[DataProvider('trays')]
    public function testStateAndArgumentsThatDecideTogetherAreTested(string $source): void
    {
        $plan = $this->assertMeaningful($source, ['!$this->empty && $size > ' => '$size > ', '$this->empty = false' => '$this->empty = $size === 0'])['Tray::add'];
        $limited = $this->plansOf($source, new GenerationLimitsPolicy(inputs: 2))['Tray::add'];

        self::assertSame(['return path 1' => 'covered', 'return path 2' => 'covered', 'operand 1 making condition 1 false' => 'covered', 'operand 2 making condition 1 false' => 'covered'], self::coverage($plan));
        self::assertSame('unresolved', self::coverage($limited)['operand 1 making condition 1 false']);
        self::assertSame(self::effects($plan), self::effects($this->plansOf($source)['Tray::add']));
    }

    #[DataProvider('trays')]
    public function testAStateThatDecidesIsComparedWithOneThatDoesNot(string $source): void
    {
        $plan = $this->plansOf($source, new GenerationLimitsPolicy(inputs: 8))['Tray::add'];
        $inputs = array_map(static fn (TestCaseData $case): string => $case->input->describe(), $plan->cases);
        $size = str_contains($source, '786432') ? 786433 : 11;

        self::assertContains("\$size = {$size}, \$this = new \\Tray()", $inputs);
        self::assertContains("\$size = {$size}, \$this = new \\Tray()->add(0)", $inputs);
    }

    /** @return iterable<string, array{string}> */
    public static function trays(): iterable
    {
        foreach ([10, 786432] as $limit) {
            yield "limit of {$limit}" => [<<<PHP
                #[\PHPVerify\Invariant('\$this->used >= 0 && (\$this->used === 0 || !\$this->empty)')]
                final class Tray
                {
                    private int \$used = 0;
                    private bool \$empty = true;
                    #[Requires('\$size >= 0')]
                    #[Modifies('\$this->used')]
                    #[Modifies('\$this->empty')]
                    #[Ensures('\$result === (\PHPVerify\old(\$this->empty) || \PHPVerify\old(\$this->used) + \$size <= {$limit})')]
                    #[Ensures('\$this->used === \PHPVerify\old(\$this->used) + (\$result ? \$size : 0) && \$this->empty === (\PHPVerify\old(\$this->empty) && !\$result)')]
                    public function add(int \$size): bool
                    {
                        if (!\$this->empty && \$size > {$limit} - \$this->used) { return false; }
                        \$this->used += \$size;
                        \$this->empty = false;
                        return true;
                    }
                }
                PHP];
        }
    }

    /**
     * @param array<string, string> $expected Coverage by decision.
     * @param array<string, string> $deviations Faults by the code they replace.
     */
    #[DataProvider('decisions')]
    public function testEveryOperandDecidesConditionsAlone(string $source, array $expected, array $deviations): void
    {
        $plan = $this->assertMeaningful($source, $deviations)['f'];

        self::assertSame($expected, array_filter(self::coverage($plan), static fn (string $outcome): bool => str_starts_with($outcome, 'operand'), ARRAY_FILTER_USE_KEY));
    }

    /** @return iterable<string, array{string, array<string, string>, array<string, string>}> */
    public static function decisions(): iterable
    {
        yield 'guard' => ['#[Ensures(\'$result === ($s !== null && $s !== "" && $x > 3 ? 1 : 2)\')] function f(?string $s, int $x): int { if ($s === null || $s === "" || $x <= 3) { return 2; } return 1; }', ['operand 1 making condition 1 true' => 'covered', 'operand 2 making condition 1 true' => 'covered', 'operand 3 making condition 1 true' => 'covered'], ['$s === null ||' => 'false ||', '|| $s === ""' => '', '|| $x <= 3)' => ')']];
        yield 'nested operands' => ['#[Ensures(\'$result === (!$a && ($b || $n > 5))\')] function f(bool $a, bool $b, int $n): bool { if ($a || !($b || $n > 5)) { return false; } return true; }', ['operand 1 making condition 1 true' => 'covered', 'operand 2 making condition 1 true' => 'covered', 'operand 1 making condition 2 true' => 'covered', 'operand 2 making condition 2 true' => 'covered'], ['if ($a ||' => 'if (', '!($b || $n > 5)' => '!($n > 5)', '|| $n > 5)) {' => ')) {']];
        yield 'operand another one implies' => ['#[Ensures(\'$result === ($x > 5 ? 1 : 2)\')] function f(int $x): int { if ($x > 5 || $x > 9) { return 1; } return 2; }', ['operand 1 making condition 1 true' => 'covered', 'operand 2 making condition 1 true' => 'unreachable'], ['$x > 5 ||' => 'false ||']];
        yield 'returned value' => ['#[Ensures(\'$result === (!$a && $n > 5)\')] function f(bool $a, int $n): bool { return !$a && $n > 5; }', [], ['return !$a &&' => 'return', '&& $n > 5; }' => '; }']];
    }

    /** @param list<string> $expected Outcomes. */
    #[DataProvider('undivided')]
    public function testConditionsTheCodeDoesNotDecideFromItsInputsAreNotDivided(string $source, array $expected): void
    {
        self::assertSame($expected, array_keys(self::coverage($this->plansOf($source)['f'])));
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function undivided(): iterable
    {
        yield 'result of a call' => ['#[Ensures(\'$result >= 0 && $result <= 1\')] function any(int $x): int { return $x > 0 ? 1 : 0; } #[Ensures(\'true\')] function f(int $x, int $y): int { $any = any($x); if ($any === 1 || $y > 5) { return 1; } return 2; }', ['return path 1', 'return path 2']];
        yield 'contract of a called function' => ['#[Requires(\'$x !== 0\')] #[Ensures(\'$x > 0 || $x < 0\')] function check(int $x): void {} #[Requires(\'$x !== 0\')] #[Ensures(\'$result === ($x > 5 ? 1 : 2)\')] function f(int $x): int { check($x); if ($x > 5) { return 1; } return 2; }', ['return path 1', 'return path 2']];
    }

    public function testAnOperandThatNoObjectLetsDecideAloneIsReported(): void
    {
        $plans = $this->plansOf(self::range("#[Requires('\$n > 0')] #[Ensures('\$result === (\$this->start >= 0 || \$n > 5)')] public function f(int \$n): bool { return \$this->start >= 0 || \$n > 5; }"));

        self::assertSame(['return path 1, true' => 'covered', 'return path 1, true (2)' => 'unresolved', 'return path 1, false' => 'unresolved'], self::coverage($plans['Range::f']));

        $plans = $this->plansOf(self::range("#[Ensures('\$result === (\$n > 5 || \$this->start >= 0)')] public function f(int \$n): bool { return \$n > 5 || \$this->start >= 0; }"));

        self::assertSame(['return path 1, true' => 'covered', 'return path 1, true (2)' => 'covered', 'return path 1, false' => 'unresolved', 'return path 1, true, decided by one operand alone' => 'unresolved'], self::coverage($plans['Range::f']));
        self::assertContains('No input found for the return path 1, true, decided by one operand alone.', $plans['Range::f']->notes);
    }

    public function testStatesForOperandsAreSoughtOnlyWithWhatTheOutcomesLeave(): void
    {
        $source = <<<'PHP'
            #[Invariant('$this->n >= 0 && $this->n <= 100 && $this->m >= 0 && $this->m <= 100')]
            final class Lock
            {
                private int $n = 0;
                private int $m = 0;
                #[Requires('$this->n < 100')]
                #[Modifies('$this->n')]
                #[Ensures('$this->n === \PHPVerify\old($this->n) + 1')]
                public function first(): void { $this->n = $this->n + 1; }
                #[Requires('$this->m < 100')]
                #[Modifies('$this->m')]
                #[Ensures('$this->m === \PHPVerify\old($this->m) + 1')]
                public function second(): void { $this->m = $this->m + 1; }
                #[Ensures('$result === ($this->n >= 6 || $this->m >= 6 ? 1 : 2)')]
                public function state(): int { if ($this->n >= 6 || $this->m >= 6) { return 1; } return 2; }
            }
            PHP;

        self::assertSame('covered', self::coverage($this->plansOf($source, new GenerationLimitsPolicy(setupSolverCalls: 300))['Lock::state'])['return path 1']);
    }

    public function testOperandsThatStayUncertainLeaveQueriesForBoundaries(): void
    {
        $plan = $this->plansOf('#[Ensures(\'$x > 0 || $result === 0\')] function any(int $x): int { return $x > 0 ? 1 : 0; } #[Ensures(\'$x > 0 || $result === ($b > 10 || $c > 11 ? 1 : 2)\')] function f(int $x, int $b, int $c): int { $any = any($x); if ($any === 1) { return 0; } if ($b > 10 || $c > 11) { return 1; } return 2; }')['f'];

        self::assertSame(['boundary value 0 of $x'], array_map(static fn (TestCaseData $case): string => $case->input->purpose, $plan->cases));
        self::assertStringContainsString('Further operands of conditions were not tried', implode("\n", $plan->notes));
    }

    public function testAnOperandWithoutAnyInputIsListedOnce(): void
    {
        $plan = $this->plansOf(self::range("#[Requires('\$n > 0')] #[Ensures('\$result === (\$this->start < 0 || \$n > 5 ? 1 : 2)')] public function f(int \$n): int { if (\$this->start < 0 || \$n > 5) { return 1; } return 2; }"))['Range::f'];

        self::assertSame(['return path 1' => 'covered', 'return path 2' => 'covered', 'operand 1 making condition 1 true' => 'unresolved', 'operand 2 making condition 1 true' => 'covered'], self::coverage($plan));
        self::assertSame(['No input found for the operand 1 making condition 1 true.'], array_values(preg_grep('/^No input found/', $plan->notes)));
    }

    public function testALimitReachedAfterTheLastInputIsNotReportedAsMissingInputs(): void
    {
        $plan = $this->plansOf('#[Ensures(\'$x > 0 || $result === 0\')] function any(int $x): int { return $x > 0 ? 1 : 0; } #[Ensures(\'$x > 0 || $result === ($b > 10 || $c > 11 || $d > 12 ? 1 : 2)\')] function f(int $x, int $b, int $c, int $d): int { $any = any($x); if ($any === 1) { return 0; } if ($b > 10 || $c > 11 || $d > 12) { return 1; } return 2; }')['f'];

        self::assertContains('Which further operands the inputs show was not established. The limit of 300 solver queries was reached.', $plan->notes);
        self::assertSame([], preg_grep('/^Further inputs were not tried/', $plan->notes));
    }

    public function testAConditionWithManyOperandsLeavesInputsForBoundaries(): void
    {
        $operands = implode(' || ', array_map(static fn (int $n): string => "\$x === {$n}", range(30, 1)));
        $plan = $this->plansOf("#[Ensures('\$result === ({$operands} ? 1 : 2)')] function f(int \$x): int { if ({$operands}) { return 1; } return 2; }")['f'];
        $coverage = self::coverage($plan);

        self::assertContains('boundary value -1 of $x', array_map(static fn (TestCaseData $case): string => $case->input->purpose, $plan->cases));
        self::assertSame('unresolved', $coverage['operand 29 making condition 1 true']);
        self::assertSame('covered', $coverage['operand 30 making condition 1 true'], 'the boundary value 1 shows it');
        self::assertStringContainsString('Further operands of conditions were not tried', implode("\n", $plan->notes));
    }

    /**
     * @param array<string, string> $expected Coverage by outcome.
     */
    #[DataProvider('states')]
    public function testObjectsAreConstructedForOutcomesThatNeedThem(string $result, array $expected): void
    {
        $plans = $this->plansOf(self::range("#[Ensures('\$result === ({$result})')] public function f(): bool { return {$result}; }"));

        self::assertSame($expected, self::coverage($plans['Range::f']));
    }

    /** @return iterable<string, array{string, array<string, string>}> */
    public static function states(): iterable
    {
        yield 'state every constructor argument matters for' => ['$this->start > 0 || $this->end < $this->total', ['return path 1, true' => 'covered', 'return path 1, true (2)' => 'covered', 'return path 1, false' => 'covered']];
        yield 'state only the solver finds' => ['$this->start === 41 && $this->end === $this->start + 1', ['return path 1, true' => 'covered', 'return path 1, false' => 'covered', 'return path 1, false (2)' => 'covered']];
        yield 'state the invariant excludes' => ['$this->end < $this->start', ['return path 1, true' => 'unreachable', 'return path 1, false' => 'covered']];
        yield 'state no constructor creates' => ['$this->start < 0', ['return path 1, true' => 'unresolved', 'return path 1, false' => 'covered']];
    }

    public function testObjectsAreConstructedForFunctionsThatNeedThem(): void
    {
        $plans = $this->plansOf(self::range('') . " #[Ensures('\$result === (\$range->start === 41 && \$n === 7)')] function f(Range \$range, int \$n): bool { return \$range->start === 41 && \$n === 7; }");

        self::assertSame(['return path 1, true' => 'covered', 'return path 1, false' => 'covered', 'return path 1, false (2)' => 'covered'], self::coverage($plans['f']));
    }

    private static function range(string $method): string
    {
        return <<<PHP
            #[\PHPVerify\Invariant('\$this->start <= \$this->end')]
            final class Range
            {
                #[Requires('0 <= \$start && \$start <= \$end && \$end <= \$total')]
                #[Ensures('\$this->start === \$start && \$this->end === \$end && \$this->total === \$total')]
                public function __construct(public readonly int \$start, public readonly int \$end, public readonly int \$total) {}
                {$method}
            }
            PHP;
    }

    public function testAnOutcomeWithoutATestIsNotCovered(): void
    {
        $limited = $this->plansOf(self::AVAILABILITY, new GenerationLimitsPolicy(inputs: 1))['availability'];
        $silent = $this->plansOf("final class Box { #[Ensures('\$this->n === \$n')] public function __construct(private int \$n) {} }")['Box::__construct'];
        $callee = "#[Ensures('\$result >= 0 && \$result <= 1')] function any(int \$x): int { return \$x > 0 ? 1 : 0; } #[Ensures('true')] function f(int \$x): bool { return any(\$x) === 1; }";

        self::assertSame(['return path 1, Conflict' => 'covered', 'return path 1, TooLarge' => 'unresolved', 'return path 1, Ready' => 'unresolved', 'operand 1 making condition 1 true' => 'unresolved', 'operand 2 making condition 1 true' => 'unresolved'], self::coverage($limited));
        self::assertSame(['return path 1' => 'unresolved'], self::coverage($silent));
        self::assertSame(['return path 1, true' => 'unresolved', 'return path 1, false' => 'unresolved'], self::coverage($this->plansOf($callee)['f']));
    }

    public function testOutcomesDoNotMultiply(): void
    {
        $operands = implode(' && ', array_map(static fn (int $n): string => "\$x !== {$n}", range(1, 30)));
        $plan = $this->plansOf("#[Ensures('\$result === ({$operands})')] function f(int \$x): bool { return {$operands}; }")['f'];

        self::assertCount(31, $plan->outcomes);
        self::assertLessThanOrEqual(20, count($plan->cases));
    }

    public function testTermsAreReadByTheirStructure(): void
    {
        self::assertSame(['and', '(= a ") ("")(")', 'b', '(f (g x) y)'], SmtTerm::parts('(and (= a ") ("")(") b (f (g x) y))'));
        self::assertSame(['a'], SmtTerm::parts('a'));
        self::assertSame([['a', false], ['b', true], ['c', false]], SmtTerm::literals('(and (not (or a (not b))) (not c))'));
        self::assertTrue(SmtTerm::excludes('(and p (not (= x n)))', '(= x n)'));
        self::assertFalse(SmtTerm::excludes('(or p (not (= x n)))', '(= x n)'));
        self::assertFalse(SmtTerm::excludes('(and p (= x n))', '(= x n)'));
        self::assertSame(['12', '(- 3)'], array_values(array_filter(['12', '(- 3)', 'x', '(- x)', '(+ 1 2)', "1\n"], SmtTerm::isInteger(...))));
        $sort = SmtBuilder::nullableSort('Int');
        self::assertSame('(f x)', SmtTerm::present(SmtBuilder::some('(f x)', $sort), $sort));
        self::assertNull(SmtTerm::present(SmtBuilder::null($sort), $sort));
        self::assertNull(SmtTerm::present('(select a x)', $sort));
        self::assertSame(SmtBuilder::let('a', '(f x)', 'b'), SmtTerm::rebind(SmtBuilder::let('a', '(f x)', '(g a)'), 'b'));
    }

    public function testConditionsReadFromATermFollowFromIt(): void
    {
        $random = new \Random\Randomizer(new \Random\Engine\Mt19937(1));
        $build = static function (int $depth) use (&$build, $random): array {
            $operator = $depth === 0 ? 'p' : ['p', 'not', 'and', 'or', '=>', 'ite'][$random->getInt(0, 5)];
            if ($operator === 'p') {
                $index = $random->getInt(0, 3);

                return ["p{$index}", static fn (int $model): bool => (bool) ($model >> $index & 1)];
            }
            $operands = array_map(static fn (): array => $build($depth - 1), range(1, ['not' => 1, '=>' => 2, 'ite' => 3][$operator] ?? $random->getInt(2, 3)));
            $values = static fn (int $model): array => array_map(static fn (array $operand): bool => $operand[1]($model), $operands);

            return ["({$operator} " . implode(' ', array_column($operands, 0)) . ')', match ($operator) {
                'not' => static fn (int $model): bool => !$values($model)[0],
                'and' => static fn (int $model): bool => !in_array(false, $values($model), true),
                'or' => static fn (int $model): bool => in_array(true, $values($model), true),
                '=>' => static fn (int $model): bool => !$values($model)[0] || $values($model)[1],
                'ite' => static fn (int $model): bool => $values($model)[0] ? $values($model)[1] : $values($model)[2],
            }];
        };
        $divided = 0;
        for ($round = 0; $round < 300; ++$round) {
            [$term, $meaning] = $build(4);
            $literals = SmtTerm::literals($term);
            $divided += count($literals) > 1 ? 1 : 0;
            foreach (range(0, 15) as $model) {
                $holds = true;
                foreach ($literals as [$literal, $value]) {
                    $holds = $holds && self::evaluate($literal, $model) === $value;
                }
                self::assertSame($meaning($model), $holds, $term);
            }
        }
        self::assertGreaterThan(50, $divided);
    }

    private static function evaluate(string $term, int $model): bool
    {
        [$operator, $operands] = [SmtTerm::parts($term)[0], array_slice(SmtTerm::parts($term), 1)];
        $values = array_map(static fn (string $operand): bool => self::evaluate($operand, $model), $operands);

        return match ($operator) {
            'not' => !$values[0],
            'and' => !in_array(false, $values, true),
            'or' => in_array(true, $values, true),
            '=>' => !$values[0] || $values[1],
            'ite' => $values[0] ? $values[1] : $values[2],
            default => (bool) ($model >> (int) substr($operator, 1) & 1),
        };
    }

    /** @return array<string, string> Coverage by outcome. */
    private static function coverage(TestPlanData $plan): array
    {
        return array_column(array_map(static fn (OutcomeCoverageData $outcome): array => [$outcome->outcome, $outcome->coverage->value], $plan->outcomes), 1, 0);
    }
}
