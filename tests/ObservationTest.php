<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPVerify\Generation\PhpUnit\GeneratedTestReader;
use PHPVerify\Generation\Policy\GenerationLimitsPolicy;
use PHPVerify\Solver\Solver;
use PHPVerify\Solver\SolverResult;
use PHPVerify\Solver\SolverStatus;

require_once __DIR__ . '/GeneratedTestsTestCase.php';

/**
 * State that generated tests compare after a call, as far as contracts determine it.
 */
final class ObservationTest extends GeneratedTestsTestCase
{
    private const string POINT = 'final class P { private int $x; #[Ensures(\'$this->x === $x\')] public function __construct(int $x) { $this->x = $x; } #[Modifies(\'$this\')] #[Ensures(\'$this->x === $x\')] public function move(int $x): void { $this->x = $x; } #[Ensures(\'$result === $this->x\')] public function x(): int { return $this->x; } } ';

    /**
     * @param array<string, string> $deviations
     * @param array<string, array<string, string>> $expected Some of the outcomes by declaration.
     */
    #[DataProvider('implementations')]
    public function testGeneratedTestsAcceptTheImplementationAndRejectDeviations(string $source, array $deviations, array $expected): void
    {
        $plans = $this->assertMeaningful($source, $deviations);

        foreach ($expected as $declaration => $effects) {
            self::assertSame($effects, array_replace($effects, array_intersect_key(self::effects($plans[$declaration]), $effects)));
            self::assertSame([], array_diff_key($effects, self::effects($plans[$declaration])), $declaration);
        }
    }

    /**
     * @return iterable<string, array{string, array<string, string>, array<string, array<string, string>>}>
     */
    public static function implementations(): iterable
    {
        yield 'void methods and constructors' => [
            self::POINT,
            ['{ $this->x = $x; } #[Mod' => '{ $this->x = $x === 3 ? 4 : $x; } #[Mod', '{ $this->x = $x; } #[Ens' => '{ $this->x = $x === 0 ? 1 : $x; } #[Ens'],
            ['P::__construct' => ['$x = 3' => 'returns, then $result->x() is 3'], 'P::move' => ['$x = 3, $this = new \P(3)' => 'returns, then $this->x() is 3']],
        ];
        yield 'state beside a result, changed and kept' => [
            'final class Till { private int $sum; private bool $open; #[Requires(\'$sum >= 0 && $sum < 100\')] #[Ensures(\'$this->sum === $sum && $this->open === true\')] public function __construct(int $sum) { $this->sum = $sum; $this->open = true; } '
            . '#[Modifies(\'$this->sum\')] #[Ensures(\'$result === \PHPVerify\old($this->sum) && $this->sum === 0\')] public function clear(): int { $sum = $this->sum; $this->sum = 0; return $sum; } #[Ensures(\'$result === $this->sum\')] public function sum(): int { return $this->sum; } #[Ensures(\'$result === $this->open\')] public function open(): bool { return $this->open; } }',
            ['$this->sum = 0; return' => 'return', 'return $sum; }' => '$this->open = false; return $sum; }', 'return $sum;' => 'return 0;'],
            ['Till::clear' => ['$this = new \Till(3)' => 'returns 3, then $this->sum() is 0, $this->open() is true']],
        ];
        yield 'results and state that queries describe' => [
            'final class Till { private int $sum; #[Requires(\'$sum >= 0 && $sum < 100\')] #[Ensures(\'$this->sum === $sum\')] public function __construct(int $sum) { $this->sum = $sum; } #[Ensures(\'$result === $this->sum\')] public function sum(): int { return $this->sum; } '
            . '#[Ensures(\'$result === $this->sum\')] private function hidden(): int { return $this->sum; } #[Requires(\'$n > 0\')] #[Ensures(\'$result === ($this->sum() >= $n)\')] public function covers(int $n): bool { return $this->sum >= $n; } '
            . '#[Requires(\'$n > 0 && $this->covers($n) && $this->hidden() >= 0\')] #[Modifies(\'$this\')] #[Ensures(\'$result === \PHPVerify\old($this->hidden()) && $this->sum() === \PHPVerify\old($this->sum()) - $n\')] public function take(int $n): int { $sum = $this->sum; $this->sum = $sum - $n; return $sum; } }',
            ['$this->sum = $sum - $n;' => '$this->sum = $sum;', 'return $sum; }' => 'return $this->sum; }', 'return $this->sum >= $n;' => 'return $this->sum > $n;'],
            ['Till::take' => ['$n = 1, $this = new \Till(3)' => 'returns 3, then $this->sum() is 2']],
        ];
        yield 'classes naming themselves' => [
            'final class Link { #[Ensures(\'$this->value === $value && $this->next === $next\')] public function __construct(private int $value, private ?self $next = null) {} #[Ensures(\'$result === $this->value\')] public function value(): int { return $this->value; } '
            . '#[Requires(\'$value < 100\')] #[Ensures(\'$result->value() === $value && $result->next === $this\')] public function push(int $value): self { return new self($value, $this); } #[Ensures(\'$result === ($this->value === $other->value)\')] public function equals(self $other): bool { return $this->value === $other->value; } }',
            ['return new self($value, $this);' => 'return new self($value + 1, $this);', 'return $this->value === $other->value;' => 'return $this !== $other;'],
            [],
        ];
        yield 'state only a transition determines' => [
            '#[Transition(\'$this->id === \PHPVerify\old($this->id)\')] #[Transition(\'$this->uses === \PHPVerify\old($this->uses) + ($this->on === \PHPVerify\old($this->on) ? 0 : 1)\')] '
            . 'final class Lamp { private int $id; private int $uses; private bool $on; #[Ensures(\'$this->id === $id && $this->uses === 0 && $this->on === false\')] public function __construct(int $id) { $this->id = $id; $this->uses = 0; $this->on = false; } '
            . '#[Requires(\'$this->uses < 100\')] #[Modifies(\'$this\')] #[Ensures(\'$this->on !== \PHPVerify\old($this->on)\')] public function toggle(): void { $this->on = !$this->on; $this->uses = $this->uses + 1; } '
            . '#[Requires(\'$this->uses < 200\')] #[Modifies(\'$this\')] #[Ensures(\'false\')] #[Throws(\LogicException::class, ensures: \'!$this->on\')] public function fail(): void { if ($this->on) { $this->off(); } throw new \LogicException(); } '
            . '#[Requires(\'$this->on && $this->uses < 200\')] #[Modifies(\'$this\')] #[Ensures(\'!$this->on\')] private function off(): void { $this->on = false; $this->uses = $this->uses + 1; } '
            . '#[Ensures(\'$result === $this->id\')] public function id(): int { return $this->id; } #[Ensures(\'$result === $this->uses\')] public function uses(): int { return $this->uses; } }',
            [
                '$this->on = !$this->on; $this->uses = $this->uses + 1;' => '$this->on = !$this->on;',
                'public function toggle(): void {' => 'public function toggle(): void { $this->id = 7;',
                'throw new \LogicException();' => '$this->uses = 9; throw new \LogicException();',
            ],
            [
                'Lamp::toggle' => ['$this = new \Lamp(3)' => 'returns, then $this->id() is 3, $this->uses() is 1'],
                'Lamp::fail' => ['$this = new \Lamp(3)' => 'throws \LogicException, then $this->id() is 3, $this->uses() is 0'],
            ],
        ];
        yield 'state after an exception' => [
            'final class Seat { private int $taken; #[Ensures(\'$this->taken === 0\')] public function __construct() { $this->taken = 0; } '
            . '#[Modifies(\'$this\')] #[Ensures(\'$n > 0 && $n < 5 && $this->taken === $n\')] #[Throws(\DomainException::class, ensures: \'($n <= 0 || $n >= 5) && $this->taken === \PHPVerify\old($this->taken)\')] '
            . 'public function take(int $n): void { if ($n <= 0 || $n >= 5) { throw new \DomainException(); } $this->taken = $n; } #[Ensures(\'$result === $this->taken\')] public function taken(): int { return $this->taken; } }',
            [
                '{ throw new \DomainException(); }' => '{ $this->taken = 9; throw new \DomainException(); }',
                'throw new \DomainException()' => 'throw new \RuntimeException()',
                'throw new \DomainException();' => 'return;',
                'if ($n <= 0 || $n >= 5) {' => 'if ($n < 0 || $n >= 5) {',
                '$this->taken = $n; }' => '}',
            ],
            ['Seat::take' => ['$n = 1, $this = new \Seat()->take(3)' => 'returns, then $this->taken() is 1', '$n = 0, $this = new \Seat()->take(3)' => 'throws \DomainException, then $this->taken() is 3']],
        ];
        yield 'state after an exception where the contract also permits a return' => [
            'final class Seat { private int $taken; #[Ensures(\'$this->taken === 7\')] public function __construct() { $this->taken = 7; } #[Modifies(\'$this\')] #[Ensures(\'$this->taken === $n\')] #[Throws(\DomainException::class, ensures: \'$this->taken === \PHPVerify\old($this->taken)\')] '
            . 'public function take(int $n): void { if ($n <= 0) { throw new \DomainException(); } $this->taken = $n; } #[Ensures(\'$result === $this->taken\')] public function taken(): int { return $this->taken; } }',
            ['{ throw new \DomainException(); }' => '{ $this->taken = $n; throw new \DomainException(); }'],
            ['Seat::take' => ['$n = 0, $this = new \Seat()->take(3)' => 'throws \DomainException, then $this->taken() is 3']],
        ];
        yield 'state an exception changes' => [
            'final class Lock { private int $tries; #[Ensures(\'$this->tries === 0\')] public function __construct() { $this->tries = 0; } #[Requires(\'$this->tries < 100\')] #[Modifies(\'$this\')] #[Ensures(\'false\')] #[Throws(\LogicException::class, ensures: \'$this->tries === \PHPVerify\old($this->tries) + 1\')] '
            . 'public function fail(): void { $this->tries = $this->tries + 1; throw new \LogicException(); } #[Ensures(\'$result === $this->tries\')] public function tries(): int { return $this->tries; } }',
            ['$this->tries = $this->tries + 1; ' => ''],
            ['Lock::fail' => ['$this = new \Lock()' => 'throws \LogicException, then $this->tries() is 1']],
        ];
        yield 'state that differs in what can be observed' => [
            self::POINT . 'final class Box { public ?P $p; private int $n; #[Ensures(\'$this->p === $p && $this->n === 0\')] public function __construct(?P $p) { $this->p = $p; $this->n = 0; } '
            . '#[Modifies(\'$this->n\')] #[Ensures(\'$this->n === 1\')] public function touch(): void { $this->n = 1; } #[Ensures(\'$result === $this->n\')] public function n(): int { return $this->n; } }',
            ['{ $this->n = 1; }' => '{ $this->n = 1; $this->p = null; }', '$this->n = 1; }' => '}'],
            ['Box::touch' => ['$this = new \Box(null)' => 'returns, then $this->p is null, $this->n() is 1', '$this = new \Box(new \P(3))' => 'returns, then $this->n() is 1, $this->p->x() is 3']],
        ];
        yield 'returned objects and those they hold' => [
            self::POINT . 'final readonly class Line { #[Ensures(\'$this->p === $p && $this->n === $n\')] public function __construct(public P $p, public ?int $n) {} } '
            . '#[Ensures(\'$result->p === $p && $result->n === $n\')] function line(P $p, ?int $n): Line { return new Line($p, $n); }',
            ['return new Line($p, $n)' => 'return new Line($p, $n ?? 0)', 'return new Line($p' => 'return new Line(new P($p->x())', 'new Line($p, $n);' => 'new Line($p, 3);'],
            ['line' => ['$p = new \P(3), $n = null' => 'returns, then $result->p === $p is true, $result->n is null, $result->p->x() is 3']],
        ];
        yield 'returned objects that were given' => [
            self::POINT . '#[Ensures(\'$result === ($first ? $a : $b)\')] function choose(bool $first, P $a, P $b): ?P { return $first ? $a : $b; }',
            ['return $first ? $a : $b' => 'return $first ? $b : $a', 'return $first ?' => 'return clone $first ?'],
            ['choose' => ['$first = true, $a = new \P(3), $b = new \P(1)' => 'returns, then $result === $a is true, $result === $b is false, $result->x() is 3']],
        ];
        yield 'changed arguments' => [
            self::POINT . '#[Modifies(\'$state\')] #[Ensures(\'$result === $exception && $state->x === $exception\')] function put(P $state, P $other, int $exception): int { $state->move($exception); return $exception; }',
            ['$state->move($exception); return' => '$other->move($exception); return'],
            ['put' => ['$state = new \P(3), $other = new \P(3), $exception = 7' => 'returns 7, then $state->x() is 7']],
        ];
    }

    #[DataProvider('unobserved')]
    public function testOnlyWhatContractsDetermineIsObserved(string $members, string $effect): void
    {
        $source = '#[Ensures(\'$result === $n\')] function slow(int $n): int { $i = 0; if ($n > 0) { /** @invariant $i >= 0 && $i <= $n @variant $n - $i */ while ($i < $n) { ++$i; } return $i; } return $n; } '
            . 'final class C { private int $n; ' . $members . ' #[Ensures(\'$this->n === 0\')] public function __construct() { $this->n = 0; } #[Modifies(\'$this\')] #[Ensures(\'$this->n === 1\')] public function set(): void { $this->n = 1; } }';

        self::assertSame($effect, self::effects($this->plansOf($source, new GenerationLimitsPolicy(calls: 0))['C::set'])['$this = new \C()'] ?? '');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unobserved(): iterable
    {
        $query = static fn (string $contract, string $declaration): string => "#[Ensures('{$contract}')] {$declaration}";
        yield 'verified query' => [$query('$result === $this->n', 'public function n(): int { return $this->n; }'), 'returns, then $this->n() is 1'];
        yield 'nothing' => ['', ''];
        yield 'query whose contract leaves the result open' => [$query('$result >= 0 || $result < 0', 'public function n(): int { return $this->n; }'), ''];
        yield 'query without a contract' => ['public function n(): int { return $this->n; }', ''];
        yield 'disproved query' => [$query('$result === 5', 'public function n(): int { return $this->n; }'), ''];
        yield 'private query' => [$query('$result === $this->n', 'private function n(): int { return $this->n; }'), ''];
        yield 'static method' => [$query('$result === 1', 'public static function n(): int { return 1; }'), ''];
        yield 'method with a parameter' => [$query('$result === $this->n', 'public function n(int $x = 0): int { return $this->n; }'), ''];
        yield 'method that may change the object' => ["#[Modifies('\$this')] " . $query('$result === 1 && $this->n === 1', 'public function n(): int { $this->n = 1; return 1; }'), ''];
        yield 'query that may throw' => ['#[Throws(\LogicException::class, ensures: \'$this->n === 7\')] ' . $query('$result === $this->n', 'public function n(): int { if ($this->n === 7) { throw new \LogicException(); } return $this->n; }'), ''];
        yield 'query whose precondition holds' => ['#[Requires(\'$this->n === 1\')] ' . $query('$result === 1', 'public function n(): int { return $this->n; }'), 'returns, then $this->n() is 1'];
        yield 'query whose precondition fails' => ['#[Requires(\'$this->n === 0\')] ' . $query('$result === 0', 'public function n(): int { return $this->n; }'), ''];
        yield 'query with a loop' => [$query('$result === $this->n', 'public function n(): int { return \slow($this->n); }'), ''];
        yield 'void method' => ['#[Ensures(\'true\')] public function n(): void {}', ''];
        yield 'query returning an object' => [$query('$result === $this', 'public function n(): C { return $this; }'), ''];
    }

    public function testQueriesAreNotCalledWhereTheirPreconditionMayFail(): void
    {
        $source = 'final class C { private int $n; #[Ensures(\'$this->n === 0\')] public function __construct() { $this->n = 0; } #[Modifies(\'$this\')] #[Ensures(\'$this->n >= 1\')] public function set(): void { $this->n = 2; } #[Requires(\'$this->n === 1\')] #[Ensures(\'$result === 1\')] public function n(): int { return $this->n; } }';

        self::assertSame([], self::effects($this->plansOf($source, new GenerationLimitsPolicy(calls: 0))['C::set']), 'The contract of set() permits a state that n() does not.');
    }

    public function testPropertiesAreObservedOnlyWherePublicAndDetermined(): void
    {
        $source = 'final class C { public int $a; public int $b; protected int $c; #[Ensures(\'$this->a === 0 && $this->b === 0 && $this->c === 0\')] public function __construct() { $this->a = 0; $this->b = 0; $this->c = 0; } #[Modifies(\'$this\')] #[Ensures(\'$this->a === 1 && $this->c === 1\')] public function set(): void { $this->a = 1; $this->b = 1; $this->c = 1; } }';
        $plans = $this->plansOf($source, new GenerationLimitsPolicy(calls: 0));

        self::assertSame(['$this = new \C()' => 'returns, then $this->a is 1'], self::effects($plans['C::set']));
    }

    public function testATransitionIsObservedOnlyWhereItLeavesOneState(): void
    {
        $source = '#[Transition(\'$this->n >= \PHPVerify\old($this->n)\')] final class C { private int $n; #[Ensures(\'$this->n === $n\')] public function __construct(int $n) { $this->n = $n; } #[Modifies(\'$this\')] #[Ensures(\'true\')] public function set(): void { if ($this->n < 9) { $this->n = 9; } } #[Ensures(\'$result === $this->n\')] public function n(): int { return $this->n; } }';

        self::assertSame(['$this = new \C(\PHP_INT_MAX)' => 'returns, then $this->n() is \PHP_INT_MAX'], self::effects($this->plansOf($source)['C::set']));
    }

    public function testMethodsThatMayChangeNothingAreNotFollowedByObservations(): void
    {
        $effects = self::effects($this->plansOf(self::POINT, new GenerationLimitsPolicy(calls: 0))['P::x']);

        self::assertSame('returns 3', $effects['$this = new \P(3)']);
    }

    /**
     * @param list<string> $notes
     */
    #[DataProvider('limits')]
    public function testObservationsAreLimited(GenerationLimitsPolicy $limits, string $effect, array $notes, bool $decided): void
    {
        $source = 'final readonly class C { #[Ensures(\'$this->a === $a && $this->b === $b\')] public function __construct(public int $a, public int $b) {} } #[Ensures(\'$result->a === 1 && $result->b === 2\')] function c(): C { return new C(1, 2); }';
        $plan = $this->plansOf($source, $limits)['c'];

        self::assertSame($effect, self::effects($plan)[''] ?? '');
        self::assertSame($notes, $plan->notes);
        self::assertSame($decided, $plan->decided);
    }

    /**
     * @return iterable<string, array{GenerationLimitsPolicy, string, list<string>, bool}>
     */
    public static function limits(): iterable
    {
        yield 'default' => [new GenerationLimitsPolicy(), 'returns, then $result->a is 1, $result->b is 2', [], true];
        yield 'one observation' => [new GenerationLimitsPolicy(observations: 1), 'returns, then $result->a is 1', ['Further state after the calls is not compared: the limit of 1 observations was reached.'], true];
        yield 'none' => [new GenerationLimitsPolicy(observations: 0), '', ['Further state after the calls is not compared: the limit of 0 observations was reached.'], true];
        yield 'queries for one' => [new GenerationLimitsPolicy(observationSolverCalls: 2), 'returns, then $result->a is 1', ['Further state after the calls is not compared. The limit of 2 solver queries was reached.'], false];
    }

    /**
     * @param array<string, string> $effects
     */
    #[DataProvider('undecided')]
    public function testUndecidedOutcomesAreLeftOpen(string $term, SolverStatus $answer, array $effects): void
    {
        $undecided = new class ($this->solver(), $term, $answer) implements Solver {
            public function __construct(private readonly Solver $solver, private readonly string $term, private readonly SolverStatus $answer) {}

            public function check(array $symbols, string $formula): SolverResult
            {
                return str_contains($formula, $this->term) ? new SolverResult($this->answer) : $this->solver->check($symbols, $formula);
            }
        };
        $plan = $this->plansOf('final class T { private int $n; #[Ensures(\'$this->n === 0\')] public function __construct() { $this->n = 0; } #[Modifies(\'$this\')] #[Ensures(\'$this->n === 1 && $result === 5\')] public function set(): int { $this->n = 1; return 5; } #[Ensures(\'$result === $this->n\')] public function n(): int { return $this->n; } }', new GenerationLimitsPolicy(calls: 0), $undecided)['T::set'];

        self::assertSame($effects, self::effects($plan));
        self::assertFalse($plan->decided);
    }

    /**
     * @return iterable<string, array{string, SolverStatus, array<string, string>}>
     */
    public static function undecided(): iterable
    {
        yield 'observation' => ['(= g!value0 g!observed)', SolverStatus::Unknown, ['$this = new \T()' => 'returns 5']];
        yield 'observation whose value the solver did not write out' => ['(= g!value0 g!observed)', SolverStatus::Satisfiable, ['$this = new \T()' => 'returns 5']];
        yield 'result, without which the test would compare less' => ['(= g!value0 v_result)', SolverStatus::Unknown, []];
    }

    public function testObservedValuesAreListedWithTheirTest(): void
    {
        $tests = (new GeneratedTestReader())->tests('<?php class T { function testA($x, $state) {} function provideA() { yield \'one\' => [[\'$x\' => 1], [\'$s->n()\' => 2, \'plain\' => 3]]; } }');

        self::assertSame(["test_a 'one'", 'test_a \'one\' $s->n()'], array_keys($tests));
        self::assertSame('2', $tests['test_a \'one\' $s->n()']);
    }

    public function testTheCaughtExceptionDoesNotReplaceAParameter(): void
    {
        $plans = $this->assertMeaningful(
            self::POINT . 'final class Box { #[Ensures(\'$this->p === $p\')] public function __construct(public P $p) {} } #[Modifies(\'$box->p\')] #[Modifies(\'$exception\')] #[Ensures(\'false\')] #[Throws(\DomainException::class, ensures: \'$box->p === $exception && $exception->x === 9\')] function fail(Box $box, P $exception): void { $exception->move(9); $box->p = $exception; throw new \DomainException(); }',
            ['$box->p = $exception;' => '$box->p = new P(9);', '$exception->move(9);' => ''],
        );

        self::assertSame('throws \DomainException, then $box->p === $exception is true, $box->p->x() is 9, $exception->x() is 9', self::effects($plans['fail'])['$box = new \Box(new \P(3)), $exception = new \P(3)']);
    }

    public function testStateThatCannotBeReadIsNoOpenQuestion(): void
    {
        $plan = $this->plansOf(self::POINT . '#[Modifies(\'$p\')] #[Ensures(\'$result === 1 && ($p === null || $p->x === 1)\')] function reset(?P $p): int { if ($p !== null) { $p->move(1); } return 1; }')['reset'];

        self::assertSame('returns 1', self::effects($plan)['$p = null']);
        self::assertSame('returns 1, then $p->x() is 1', self::effects($plan)['$p = new \P(3)']);
        self::assertTrue($plan->decided, 'The solver answered every query.');
    }

    public function testValuesThatAreNeverComparedDoNotCountAsObservations(): void
    {
        $source = self::POINT . 'final class Box { public P $p; public int $n; #[Ensures(\'$this->n === 0\')] public function __construct(P $p) { $this->p = $p; $this->n = 0; } #[Ensures(\'$result === $this\')] public function same(): Box { return $this; } #[Ensures(\'$result === 5\')] public function five(): int { return 5; } } #[Modifies(\'$box->n\')] #[Ensures(\'$box->n === 2\')] function set(Box $box): void { $box->n = 2; }';

        self::assertSame('returns, then $box->n is 2, $box->five() is 5', self::effects($this->plansOf($source, new GenerationLimitsPolicy(observations: 2))['set'])['$box = new \Box(new \P(3))']);
    }

    public function testVariablesOfTheTestDoNotReplaceParameters(): void
    {
        $this->assertMeaningful(
            self::POINT . '#[Modifies(\'$state\')] #[Ensures(\'$expected > 0 && $state->x === $expected && $result === $expected\')] #[Throws(\DomainException::class, ensures: \'$expected <= 0 && $state->x === \PHPVerify\old($state->x)\')] function put(P $state, P $exception, int $expected): int { if ($expected <= 0) { throw new \DomainException(); } $state->move($expected); return $expected; }',
            ['$state->move($expected); return' => '$exception->move($expected); return', '{ throw new \DomainException(); }' => '{ $state->move(9); throw new \DomainException(); }'],
        );
    }
}
