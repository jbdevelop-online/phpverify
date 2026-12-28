<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPVerify\Solver\Solver;
use PHPVerify\Solver\SolverResult;
use PHPVerify\Solver\SolverStatus;
use PHPVerify\Solver\Z3Solver;
use PHPVerify\SourceVerifier;
use PHPVerify\VerificationResult;
use PHPVerify\VerificationStatus;

/**
 * Class transitions: what one method call may change, checked where it returns or throws against the state where it began.
 */
final class TransitionTest extends TestCase
{
    private const string GROWS = '$this->n >= \PHPVerify\old($this->n)';

    #[DataProvider('statuses')]
    #[DataProvider('counters')]
    #[DataProvider('exits')]
    #[DataProvider('calls')]
    #[DataProvider('otherObjects')]
    #[DataProvider('vacuity')]
    #[DataProvider('unsupported')]
    public function testTransitions(string $source, string $function, VerificationStatus $expected, ?string $message = null): void
    {
        $result = $this->resultOf($source, $function);

        self::assertSame($expected, $result->status, $result->message);
        if ($message !== null) {
            self::assertStringContainsString($message, $result->message);
        }
    }

    /**
     * @return iterable<string, array{string, string, VerificationStatus, 3?: string}>
     */
    public static function statuses(): iterable
    {
        $order = static fn (string $body, string $requires = 'true'): string => <<<PHP
            enum Status { case Draft; case Paid; case Shipped; }
            #[\\PHPVerify\\Transition('\\PHPVerify\\old(\$this->status) !== \\Status::Shipped || \$this->status === \\Status::Shipped')]
            #[\\PHPVerify\\Transition('\\PHPVerify\\old(\$this->status) !== \\Status::Draft || \$this->status !== \\Status::Shipped')]
            final class Order
            {
                private Status \$status;
                #[\\PHPVerify\\Ensures('\$this->status === \\Status::Draft')]
                public function __construct() { \$this->status = Status::Draft; }
                #[\\PHPVerify\\Requires('{$requires}')]
                #[\\PHPVerify\\Modifies('\$this')]
                #[\\PHPVerify\\Ensures('true')]
                public function run(): int { {$body} return 1; }
            }
            PHP;

        yield 'permitted change of an enum' => [$order('$this->status = Status::Shipped;', '$this->status === \Status::Paid'), 'run', VerificationStatus::Verified];
        yield 'skipped state' => [$order('$this->status = Status::Shipped;'), 'run', VerificationStatus::Unknown, 'Cannot establish class transition: \PHPVerify\old($this->status) !== \Status::Draft || $this->status !== \Status::Shipped at a return.'];
        yield 'left final state' => [$order('$this->status = Status::Paid;'), 'run', VerificationStatus::Unknown, 'Cannot establish class transition: \PHPVerify\old($this->status) !== \Status::Shipped || $this->status === \Status::Shipped at a return.'];
        yield 'guarded change' => [$order('if ($this->status === Status::Draft) { $this->status = Status::Paid; }'), 'run', VerificationStatus::Verified];
        yield 'constructor starts in any state' => [$order(''), '__construct', VerificationStatus::Verified];
    }

    /**
     * @return iterable<string, array{string, string, VerificationStatus, 3?: string}>
     */
    public static function counters(): iterable
    {
        $change = "#[\\PHPVerify\\Modifies('\$this')] #[\\PHPVerify\\Ensures('true')]";

        yield 'permitted change' => [self::counter("{$change} public function run(): int { if (\$this->n < 9) { \$this->n = \$this->n + 1; } return 1; }"), 'run', VerificationStatus::Verified];
        foreach (['public', 'protected', 'private'] as $visibility) {
            yield "forbidden change in a {$visibility} method" => [self::counter("{$change} {$visibility} function run(): int { \$this->n = 0; return 1; }"), 'run', VerificationStatus::Unknown, 'Cannot establish class transition: ' . self::GROWS . ' at a return.'];
        }
        yield 'intermediate state is not an exit' => [self::counter("{$change} public function run(): int { \$old = \$this->n; \$this->n = -1; \$this->n = \$old; return 1; }"), 'run', VerificationStatus::Verified];
        yield 'unchanged state' => [self::counter("#[\\PHPVerify\\Ensures('true')] public function run(): int { return \$this->n; }"), 'run', VerificationStatus::Verified];
        yield 'unchanged state where every call must change it' => [self::counter("#[\\PHPVerify\\Ensures('true')] public function run(): int { return \$this->n; }", '$this->n > \PHPVerify\old($this->n)'), 'run', VerificationStatus::Unknown, 'class transition'];
        yield 'a postcondition may be weaker than the change' => [self::counter("#[\\PHPVerify\\Requires('\$to >= \$this->n')] {$change} public function run(int \$to): int { \$this->n = \$to; return 1; }"), 'run', VerificationStatus::Verified];
        yield 'first of several transitions is violated' => [self::counter("{$change} public function run(): int { \$this->n = 0; return 1; }", self::GROWS, '$this->n <= 9 || \PHPVerify\old($this->n) > 9'), 'run', VerificationStatus::Unknown, self::GROWS . ' at a return.'];
        yield 'last of several transitions is violated' => [self::counter("#[\\PHPVerify\\Requires('\$this->n < 99')] {$change} public function run(): int { \$this->n = 99; return 1; }", self::GROWS, '$this->n <= 9 || \PHPVerify\old($this->n) > 9'), 'run', VerificationStatus::Unknown, '$this->n <= 9 || \PHPVerify\old($this->n) > 9 at a return.'];
        yield 'transition over several properties' => [<<<'PHP'
            #[\PHPVerify\Transition('$this->a + $this->b === \PHPVerify\old($this->a + $this->b)')]
            final class Pair
            {
                #[\PHPVerify\Ensures('true')]
                public function __construct(private int $a, private int $b) {}
                #[\PHPVerify\Modifies('$this')]
                #[\PHPVerify\Ensures('true')]
                public function run(): int { $a = $this->a; $this->a = $this->b; $this->b = $a; return 1; }
            }
            PHP, 'run', VerificationStatus::Verified];
        yield 'loop keeping the relation to the entry state' => [self::counter("#[\\PHPVerify\\Requires('\$k >= 0 && \$k < 9 && \$this->n < 9')] {$change} public function run(int \$k): int { /** @invariant 0 <= \$i && \$i <= \$k && \$this->n === \\PHPVerify\\old(\$this->n) + \$i @variant \$k - \$i */ for (\$i = 0; \$i < \$k; \$i++) { \$this->n = \$this->n + 1; } return 1; }"), 'run', VerificationStatus::Verified];
        yield 'loop invariant forgetting the entry state' => [self::counter("#[\\PHPVerify\\Requires('\$k >= 0 && \$k < 9 && \$this->n < 9')] {$change} public function run(int \$k): int { /** @invariant 0 <= \$i && \$i <= \$k && \$this->n < 99 @variant \$k - \$i */ for (\$i = 0; \$i < \$k; \$i++) { if (\$this->n < 98) { \$this->n = \$this->n + 1; } } return 1; }"), 'run', VerificationStatus::Unknown, 'class transition'];
    }

    /**
     * @return iterable<string, array{string, string, VerificationStatus, 3?: string}>
     */
    public static function exits(): iterable
    {
        $throwing = static fn (string $body): string => self::counter("#[\\PHPVerify\\Requires('\$this->n > 0')] #[\\PHPVerify\\Modifies('\$this')] #[\\PHPVerify\\Throws(\\RuntimeException::class)] #[\\PHPVerify\\Ensures('true')] public function run(int \$k): int { {$body} }");

        yield 'exception before the change' => [$throwing('if ($k > 0) { throw new \RuntimeException(); } return 1;'), 'run', VerificationStatus::Verified];
        yield 'exception leaving a forbidden state' => [$throwing('$old = $this->n; $this->n = 0; if ($k > 0) { throw new \RuntimeException(); } $this->n = $old; return 1;'), 'run', VerificationStatus::Unknown, self::GROWS . ' where an exception leaves.'];
        yield 'one of several returns' => [$throwing('if ($k === 7) { $this->n = 0; return 2; } return 1;'), 'run', VerificationStatus::Unknown, 'at a return.'];
        yield 'finally restores the state' => [$throwing('$old = $this->n; try { $this->n = 0; if ($k > 0) { throw new \RuntimeException(); } } finally { $this->n = $old; } return 1;'), 'run', VerificationStatus::Verified];
        yield 'finally leaves a forbidden state' => [$throwing('try { if ($k > 0) { throw new \RuntimeException(); } } finally { $this->n = 0; } return 1;'), 'run', VerificationStatus::Unknown, 'class transition'];
        yield 'caught exception is not an exit' => [$throwing('$old = $this->n; try { $this->n = 0; throw new \RuntimeException(); } catch (\RuntimeException $e) { $this->n = $old; } return 1;'), 'run', VerificationStatus::Verified];
        yield 'unreachable forbidden exit' => [$throwing('if ($k > 5 && $k < 3) { $this->n = 0; return 2; } return 1;'), 'run', VerificationStatus::Verified];
    }

    /**
     * @return iterable<string, array{string, string, VerificationStatus, 3?: string}>
     */
    public static function calls(): iterable
    {
        $set = <<<'PHP'
            #[\PHPVerify\Modifies('$this')]
            #[\PHPVerify\Ensures('$this->n === $to')]
            private function set(int $to): int { $this->n = $to; return 1; }
            PHP;
        $raise = str_replace("#[\\PHPVerify\\Modifies", "#[\\PHPVerify\\Requires('\$to >= \$this->n')]\n#[\\PHPVerify\\Modifies", $set);
        $run = static fn (string $body, string $requires = '$this->n < 9'): string => "#[\\PHPVerify\\Requires('{$requires}')] #[\\PHPVerify\\Modifies('\$this')] #[\\PHPVerify\\Ensures('true')] public function run(): int { {$body} return 1; }";

        yield 'private helper is held to the transition' => [self::counter($set . $run('$old = $this->n; $this->set(0); $this->set($old);')), 'set', VerificationStatus::Unknown, 'class transition'];
        yield 'caller restoring the state cannot use such a helper' => [self::counter($set . $run('$old = 5; $this->set(0); $this->set($old);', 'true')), 'run', VerificationStatus::Unknown, 'not verified'];
        yield 'nested calls' => [self::counter($raise . $run('$this->set($this->n + 1); $this->set($this->n + 1);')), 'run', VerificationStatus::Verified];
        yield 'complete effect starts at the entry of the caller' => [self::counter($raise . $run('$this->n = -5; $this->set(-4);')), 'run', VerificationStatus::Unknown, 'class transition'];
        yield 'relation that is not transitive' => [self::counter(str_replace('$to >= $this->n', '$to === $this->n + 1', $raise) . $run('$this->set($this->n + 1); $this->set($this->n + 1);'), '$this->n <= \PHPVerify\old($this->n) + 1'), 'run', VerificationStatus::Unknown, 'class transition'];
        yield 'each call of a relation that is not transitive' => [self::counter(str_replace('$to >= $this->n', '$to === $this->n + 1', $raise) . $run('$this->set($this->n + 1); $this->set($this->n + 1);'), '$this->n <= \PHPVerify\old($this->n) + 1'), 'set', VerificationStatus::Verified];
    }

    /**
     * @return iterable<string, array{string, string, VerificationStatus, 3?: string}>
     */
    public static function otherObjects(): iterable
    {
        $contract = "#[\\PHPVerify\\Modifies('\$other')] #[\\PHPVerify\\Ensures('true')]";
        $only = 'can only be written through $this';

        yield 'write to another instance' => [self::counter("{$contract} public function run(Counter \$other): int { \$other->n = 0; return 1; }"), 'run', VerificationStatus::Unknown, $only];
        yield 'write through an alias of $this' => [self::counter("#[\\PHPVerify\\Modifies('\$this')] #[\\PHPVerify\\Ensures('true')] public function run(): int { \$self = \$this; \$self->n = 0; return 1; }"), 'run', VerificationStatus::Unknown, $only];
        yield 'write through a reassigned parameter' => [self::counter("#[\\PHPVerify\\Modifies('\$this')] #[\\PHPVerify\\Ensures('true')] public function run(Counter \$other): int { \$other = \$this; \$other->n = 0; return 1; }"), 'run', VerificationStatus::Unknown, $only];
        yield 'write in a static method' => [self::counter("{$contract} public static function run(Counter \$other): int { \$other->n = 0; return 1; }"), 'run', VerificationStatus::Unknown, $only];
        yield 'write to an existing object in a constructor' => [<<<'PHP'
            #[\PHPVerify\Transition('$this->n >= \PHPVerify\old($this->n)')]
            final class Counter
            {
                private int $n;
                #[\PHPVerify\Modifies('$other')]
                #[\PHPVerify\Ensures('true')]
                public function __construct(Counter $other) { $this->n = 0; $other->n = 0; }
            }
            PHP, '__construct', VerificationStatus::Unknown, $only];
        yield 'explicit constructor call on an existing object' => [self::counter("{$contract} public static function run(Counter \$other): int { \$other->__construct(0); return 1; }"), 'run', VerificationStatus::Unknown, 'Unsupported call to ->__construct()'];

        $step = "#[\\PHPVerify\\Requires('\$this->n < 9')] #[\\PHPVerify\\Modifies('\$this')] #[\\PHPVerify\\Ensures('\$this->n === \\PHPVerify\\old(\$this->n) + 1')] public function step(): int { \$this->n = \$this->n + 1; return 1; }";
        $once = '$this->n <= \PHPVerify\old($this->n) + 1';
        $twice = "{$contract} public function run(Counter \$other): int { \$other->step(); \$other->step(); return 1; }";
        yield 'calls on a parameter that may be $this' => [self::counter("{$step} #[\\PHPVerify\\Requires('\$other->n < 5')] {$twice}", $once), 'run', VerificationStatus::Unknown, 'class transition'];
        yield 'calls on a parameter that is not $this' => [self::counter("{$step} #[\\PHPVerify\\Requires('\$other->n < 5 && \$other !== \$this')] {$twice}", $once), 'run', VerificationStatus::Verified];
    }

    /**
     * @return iterable<string, array{string, string, VerificationStatus, 3?: string}>
     */
    public static function vacuity(): iterable
    {
        $body = "#[\\PHPVerify\\Modifies('\$this')] #[\\PHPVerify\\Ensures('true')] public function run(): int { \$this->n = 0; return 1; }";

        yield 'contradictory preconditions' => [self::counter("#[\\PHPVerify\\Requires('\$this->n > 5 && \$this->n < 3')] {$body}"), 'run', VerificationStatus::Unknown, 'unsatisfiable'];
        yield 'preconditions contradicting an invariant' => ["#[\\PHPVerify\\Invariant('\$this->n >= 0')] " . str_replace("#[\\PHPVerify\\Ensures('\$this->n === \$n')]", "#[\\PHPVerify\\Requires('\$n >= 0')] #[\\PHPVerify\\Ensures('true')]", self::counter("#[\\PHPVerify\\Requires('\$this->n < 0')] {$body}")), 'run', VerificationStatus::Unknown, 'unsatisfiable'];
        yield 'contradictory transitions' => [self::counter("#[\\PHPVerify\\Ensures('true')] public function run(): int { return 1; }", '$this->n > \PHPVerify\old($this->n)', '$this->n < \PHPVerify\old($this->n)'), 'run', VerificationStatus::Unknown, 'class transition'];
        yield 'undefined transition' => [self::counter("#[\\PHPVerify\\Ensures('true')] public function run(): int { return 1; }", '$this->n % \PHPVerify\old($this->n) === 0'), 'run', VerificationStatus::Unknown, 'class transition'];
        yield 'transition defined where it is reached' => [self::counter("#[\\PHPVerify\\Requires('\$this->n > 0')] #[\\PHPVerify\\Ensures('true')] public function run(): int { return 1; }", '$this->n % \PHPVerify\old($this->n) === 0'), 'run', VerificationStatus::Verified];
    }

    /**
     * @return iterable<string, array{string, string, VerificationStatus, 3?: string}>
     */
    public static function unsupported(): iterable
    {
        $read = "#[\\PHPVerify\\Ensures('true')] public function run(): int { return 1; }";
        $states = 'Unsupported transition: it must relate';
        $own = 'Unsupported transition: it may read only';
        foreach ([
            'only the resulting state' => ['$this->n >= 0', $states],
            'only the entry state' => ['\PHPVerify\old($this->n) >= 0', $states],
            'only the entry state, compared with itself' => ['\PHPVerify\old($this->n) === \PHPVerify\old($this->n)', $states],
            'old of a constant' => ['$this->n >= \PHPVerify\old(0)', $states],
            'another variable' => ['$n >= \PHPVerify\old($this->n)', $own],
            'the result' => ['$result >= \PHPVerify\old($this->n) + $this->n', $own],
            'an unknown property' => ['$this->missing >= \PHPVerify\old($this->n)', $own],
            'a method call' => ['$this->run() >= \PHPVerify\old($this->n) + $this->n', $own],
            'a public mutable property' => ['$this->open >= \PHPVerify\old($this->open)', $own],
            'an object' => ['$this->held === \PHPVerify\old($this->held)', $own],
            'a user function' => ['\helper($this->n) >= \PHPVerify\old($this->n)', 'Unsupported'],
            'an assignment' => ['($this->n = 5) >= \PHPVerify\old($this->n)', 'Unsupported'],
            'a value that is not Boolean' => ['$this->n + \PHPVerify\old($this->n)', 'Expected Bool'],
            'no expression' => ['', 'exactly one expression'],
        ] as $name => [$transition, $message]) {
            yield "transition reading {$name}" => [str_replace('private int $n;', 'private int $n; public int $open = 0; private ?Counter $held = null;', self::counter($read, $transition)), 'run', VerificationStatus::Unknown, $message];
        }
        yield 'transition that is not a literal' => [str_replace("Transition('" . self::GROWS . "')", 'Transition(RULE)', self::counter($read)), 'run', VerificationStatus::Unknown, 'one literal string'];
        yield 'transition on a method' => ["final class A { #[\\PHPVerify\\Transition('true')] #[\\PHPVerify\\Ensures('true')] public function run(): int { return 1; } }", 'run', VerificationStatus::Unknown, 'declare it on the class'];
        yield 'transition on an enum' => ["#[\\PHPVerify\\Transition('true')] enum E { case A; #[\\PHPVerify\\Ensures('true')] public function run(): int { return 1; } }", 'run', VerificationStatus::Unknown, 'Unsupported transition on E'];
        yield 'transition on an implemented interface' => ["#[\\PHPVerify\\Transition('true')] interface Base {} interface I extends Base {} " . str_replace('final class Counter', 'final class Counter implements I', self::counter($read)), 'run', VerificationStatus::Unknown, 'Unsupported transition on Base'];
        yield 'class that is not final' => [str_replace('final class', 'class', self::counter($read)), 'run', VerificationStatus::Unknown, 'only final classes'];
        yield 'compound assignment' => [self::counter("#[\\PHPVerify\\Modifies('\$this')] #[\\PHPVerify\\Ensures('true')] public function run(): int { \$this->n += 1; return 1; }"), 'run', VerificationStatus::Unknown, 'Only plain assignments'];
        yield 'destructuring into a property' => [self::counter("#[\\PHPVerify\\Modifies('\$this')] #[\\PHPVerify\\Ensures('true')] public function run(): int { [\$this->n] = [0]; return 1; }"), 'run', VerificationStatus::Unknown, 'Only assignments to local variables'];
        yield 'iterating into a property' => [self::counter("#[\\PHPVerify\\Modifies('\$this')] #[\\PHPVerify\\Ensures('true')] public function run(): int { foreach ([0] as \$this->n) {} return 1; }"), 'run', VerificationStatus::Unknown, 'Unsupported'];
        yield 'unset property' => [self::counter("#[\\PHPVerify\\Modifies('\$this')] #[\\PHPVerify\\Ensures('true')] public function run(): int { unset(\$this->n); return 1; }"), 'run', VerificationStatus::Unknown, 'Stmt_Unset'];
        yield 'reference to a property' => [self::counter("#[\\PHPVerify\\Modifies('\$this')] #[\\PHPVerify\\Ensures('true')] public function run(): int { \$r = &\$this->n; \$r = 0; return 1; }"), 'run', VerificationStatus::Unknown, 'Expr_AssignRef'];
    }

    #[DataProvider('methodsWithoutContract')]
    public function testMethodsWithoutContractThatMayBreakTransitionsAreReported(string $member, bool $reported): void
    {
        $names = array_map(static fn (VerificationResult $result): string => $result->name, $this->verify(self::counter($member)));

        self::assertSame($reported ? ['__construct', 'run'] : ['__construct'], $names);
        self::assertSame(['__construct'], array_map(static fn (VerificationResult $result): string => $result->name, $this->verify(preg_replace('/#\[\\\\PHPVerify\\\\Transition.*\]\n/', '', self::counter($member)) ?? '')));
        if ($reported) {
            $result = $this->resultOf(self::counter($member), 'run');
            self::assertSame(VerificationStatus::Unknown, $result->status);
            self::assertStringContainsString('Cannot establish class transition: the method has no contract', $result->message);
        }
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function methodsWithoutContract(): iterable
    {
        yield 'writing method' => ['private function run(): void { $this->n = 0; }', true];
        yield 'calling method' => ['public function run(): void { $this->other(); }', true];
        yield 'reading method' => ['public function run(): int { return $this->n; }', false];
        yield 'method passing a property, possibly by reference' => ['public function run(): int { return max($this->n, 0); }', true];
        yield 'static method writing an object' => ['public static function run(Counter $c): void { $c->n = 0; }', true];
        yield 'static method running a constructor again' => ['public static function run(Counter $c): void { $c->__construct(0); }', true];
        yield 'static method creating an object' => ['public static function run(): Counter { return new Counter(0); }', false];
    }

    #[DataProvider('constructorsWithoutContract')]
    public function testConstructorsWithoutContractAreExemptForTheirOwnObject(string $body, bool $reported): void
    {
        $source = "#[\\PHPVerify\\Transition('" . self::GROWS . "')] final class Counter { private int \$n; private array \$list = []; public function __construct(?Counter \$other) { {$body} } }";

        self::assertCount($reported ? 1 : 0, $this->verify($source));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function constructorsWithoutContract(): iterable
    {
        yield 'own property' => ['$this->n = 1;', false];
        yield 'own property updated' => ['$this->n = 1; $this->n += 2; $this->n++; $this->list[0][1] = 2;', false];
        yield 'property of an existing object' => ['$this->n = 1; $other->n = 0;', true];
        yield 'existing object inside an own assignment' => ['$this->n = $other->n = 0;', true];
        yield 'reference to an own property' => ['$other->list[] = &$this->n;', true];
        yield 'constructor of an existing object' => ['$other?->__construct(null);', true];
    }

    public function testUndecidedTransitionIsUnknown(): void
    {
        $z3 = new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3');
        $undecided = new class ($z3) implements Solver {
            public int $calls = 0;

            public function __construct(private readonly Solver $solver) {}

            public function check(array $symbols, string $condition): SolverResult
            {
                $result = $this->solver->check($symbols, $condition);
                if ($result->status === SolverStatus::Unsatisfiable && str_contains($condition, '777')) {
                    $this->calls++;

                    return new SolverResult(SolverStatus::Unknown, null, 'timeout');
                }

                return $result;
            }
        };
        $source = self::counter("#[\\PHPVerify\\Ensures('true')] public function run(): int { return 1; }", '$this->n + 777 >= \PHPVerify\old($this->n)');
        $results = (new SourceVerifier($undecided, (new ParserFactory())->createForHostVersion()))->verify("<?php {$source}");

        self::assertSame(VerificationStatus::Unknown, $results[1]->status);
        self::assertSame('Cannot establish class transition. timeout', $results[1]->message);
        self::assertSame(1, $undecided->calls);
    }

    /**
     * Declares a class with one private integer.
     */
    private static function counter(string $members, string ...$transitions): string
    {
        $attributes = implode('', array_map(static fn (string $transition): string => "#[\\PHPVerify\\Transition('{$transition}')]\n", $transitions === [] ? [self::GROWS] : $transitions));

        return $attributes . <<<PHP
            final class Counter
            {
                private int \$n;
                #[\\PHPVerify\\Ensures('\$this->n === \$n')]
                public function __construct(int \$n) { \$this->n = \$n; }
                {$members}
            }
            PHP;
    }

    private function resultOf(string $source, string $function): VerificationResult
    {
        $matching = array_values(array_filter($this->verify($source), static fn (VerificationResult $result): bool => $result->name === $function));

        return $matching[count($matching) - 1] ?? self::fail("No result for {$function}.");
    }

    /**
     * @return list<VerificationResult>
     */
    private function verify(string $source): array
    {
        return (new SourceVerifier(new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3'), (new ParserFactory())->createForHostVersion()))->verify("<?php {$source}");
    }
}
