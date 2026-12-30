<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PhpParser\Node;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPVerify\Analysis\Compiler\ContractExpressionCompiler;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\HeapData;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Semantics\BoundedIntegerSemantics;
use PHPVerify\Contract\ClassRegistry;
use PHPVerify\Contract\ContractReader;
use PHPVerify\Contract\Data\ProjectEvidenceData;
use PHPVerify\Contract\Enum\ContractKindEnum;
use PHPVerify\FunctionVerifier;
use PHPVerify\Solver\Solver;
use PHPVerify\Solver\SolverResult;
use PHPVerify\Solver\SolverStatus;
use PHPVerify\Solver\Z3Solver;
use PHPVerify\SourceVerifier;
use PHPVerify\Verification\InvariantChecker;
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
    #[DataProvider('callers')]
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
        yield 'loop invariant leaving out the relation to the entry state' => [self::counter("#[\\PHPVerify\\Requires('\$k >= 0 && \$k < 9 && \$this->n < 9')] {$change} public function run(int \$k): int { /** @invariant 0 <= \$i && \$i <= \$k && \$this->n < 99 @variant \$k - \$i */ for (\$i = 0; \$i < \$k; \$i++) { if (\$this->n < 98) { \$this->n = \$this->n + 1; } } return 1; }"), 'run', VerificationStatus::Verified];
        yield 'loop calling a method that keeps the transition' => [self::counter("{$change} public function grow(): void { if (\$this->n < 98) { \$this->n = \$this->n + 1; } } #[\\PHPVerify\\Requires('\$k >= 0')] {$change} public function run(int \$k): int { /** @invariant 0 <= \$i && \$i <= \$k @variant \$k - \$i */ for (\$i = 0; \$i < \$k; \$i++) { \$this->grow(); } return 1; }"), 'run', VerificationStatus::Verified];
        yield 'loop breaking the transition' => [self::counter("#[\\PHPVerify\\Requires('\$k >= 0 && \$k < 9 && \$this->n < 9')] {$change} public function run(int \$k): int { /** @invariant 0 <= \$i && \$i <= \$k && \$this->n < 99 && \$this->n > -99 @variant \$k - \$i */ for (\$i = 0; \$i < \$k; \$i++) { if (\$this->n > 0) { \$this->n = \$this->n - 1; } } return 1; }"), 'run', VerificationStatus::Unknown, 'class transition'];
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
    public static function callers(): iterable
    {
        $once = '$this->n <= \PHPVerify\old($this->n) + 1';
        $contract = "#[\\PHPVerify\\Requires('\$this->n < 9')] #[\\PHPVerify\\Modifies('\$this')]";
        $step = "{$contract} #[\\PHPVerify\\Ensures('\$this->n < 99')] public function step(): int { \$this->n = \$this->n + 1; return 1; } ";
        $fail = "{$contract} #[\\PHPVerify\\Ensures('\$k <= 0')] #[\\PHPVerify\\Throws(\\RuntimeException::class)] public function fail(int \$k): int { \$this->n = \$this->n + 1; if (\$k > 0) { throw new \\RuntimeException(); } return 1; } ";
        $other = "#[\\PHPVerify\\Requires('\$other->n < 5')] #[\\PHPVerify\\Requires('\$other !== \$this')] #[\\PHPVerify\\Modifies('\$other')] #[\\PHPVerify\\Ensures('true')] public function push(Counter \$other): int { \$other->step(); \$other->step(); return 1; } ";
        $static = "#[\\PHPVerify\\Requires('\$c->n < 5')] #[\\PHPVerify\\Modifies('\$c')] #[\\PHPVerify\\Ensures('true')] public static function twice(Counter \$c): int { \$c->step(); \$c->step(); return 1; } ";
        $run = static fn (string $members, string $ensures, string $body, string $requires = '$c->n === 3'): string => self::counter($members, self::GROWS, $once) . " #[\\PHPVerify\\Requires('{$requires}')] #[\\PHPVerify\\Modifies('\$c')] #[\\PHPVerify\\Ensures('{$ensures}')] function run(Counter \$c, Counter \$d): int { {$body} return 1; }";
        $verified = VerificationStatus::Verified;
        $unknown = VerificationStatus::Unknown;
        $open = 'do not follow from the callee contracts';

        yield 'caller relies on the transition of a call' => [$run($step, '$c->n === 3 || $c->n === 4', '$c->step();'), 'run', $verified];
        yield 'caller relies on no more than the transition' => [$run($step, '$c->n === 4', '$c->step();'), 'run', $unknown, $open];
        yield 'each call starts from its own state' => [$run($step, '$c->n >= 3 && $c->n <= 5', '$c->step(); $c->step();'), 'run', $verified];
        yield 'two calls are not one' => [$run($step, '$c->n <= 4', '$c->step(); $c->step();'), 'run', $unknown, $open];
        yield 'entry state of the caller survives the call' => [$run($step, '$c->n >= \PHPVerify\old($c->n)', '$c->step();', '$c->n < 9'), 'run', $verified];
        yield 'transition holds where a call throws' => [$run($fail, '$c->n === 3 || $c->n === 4', 'try { $c->fail(1); } catch (\RuntimeException $e) {}'), 'run', $verified];
        yield 'two calls that throw are not one' => [$run($fail, '$c->n <= 4', 'try { $c->fail(1); } catch (\RuntimeException $e) {} try { $c->fail(1); } catch (\RuntimeException $e) {}'), 'run', $unknown, $open];
        yield 'nothing more is known where a call throws' => [$run($fail, '$c->n === 4', 'try { $c->fail(1); } catch (\RuntimeException $e) {}'), 'run', $unknown, $open];
        yield 'transition of an unverified method is not used' => [$run(str_replace('$this->n + 1', '$this->n + 2', $step), 'true', '$c->step();', 'true'), 'run', $unknown, 'not verified'];
        yield 'method changing another object verifies' => [$run($step . $other, 'true', ''), 'push', $verified];
        yield 'transition is not known of an argument' => [$run($step . $other, '$c->n <= 4', '$d->push($c);', '$c->n === 3 && $c !== $d'), 'run', $unknown, $open];
        yield 'static method changing an object twice verifies' => [$run($step . $static, 'true', ''), 'twice', $verified];
        yield 'transition is not known of an object a static method receives' => [$run($step . $static, '$c->n <= 4', 'Counter::twice($c);'), 'run', $unknown, $open];
        yield 'constructor establishes no transition' => [$run($step, '$result === 1', '$e = new Counter(0); $e = new Counter(-5);'), 'run', $verified];
        yield 'transition of a call on the same object by another name' => [$run($step, '$c->n <= 4', '$d->step();', '$c->n === 3 && $c === $d'), 'run', $verified];
        yield 'public caller relies on its private helper' => [self::counter(str_replace('public', 'private', $step) . "#[\\PHPVerify\\Requires('\$this->n < 5')] #[\\PHPVerify\\Modifies('\$this')] #[\\PHPVerify\\Ensures('\$this->n >= \\PHPVerify\\old(\$this->n)')] public function run(): int { \$this->step(); return 1; }"), 'run', $verified];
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
            'more nodes than the limit' => ['$this->n >= \PHPVerify\old($this->n)' . str_repeat(' || true', 2100), 'node limit exceeded'],
            'no expression' => ['', 'exactly one expression'],
        ] as $name => [$transition, $message]) {
            yield "transition reading {$name}" => [str_replace('private int $n;', 'private int $n; public int $open = 0; private ?Counter $held = null;', self::counter($read, $transition)), 'run', VerificationStatus::Unknown, $message];
        }
        yield 'transition that is not a literal' => [str_replace("Transition('" . self::GROWS . "')", 'Transition(RULE)', self::counter($read)), 'run', VerificationStatus::Unknown, 'one literal string'];
        yield 'transition on a method' => ["final class A { #[\\PHPVerify\\Transition('true')] #[\\PHPVerify\\Ensures('true')] public function run(): int { return 1; } }", 'run', VerificationStatus::Unknown, 'declare it on the class'];
        yield 'transition on an enum' => ["#[\\PHPVerify\\Transition('true')] enum E { case A; #[\\PHPVerify\\Ensures('true')] public function run(): int { return 1; } }", 'run', VerificationStatus::Unknown, 'Unsupported transition on E'];
        yield 'transition on an implemented interface' => ["#[\\PHPVerify\\Transition('true')] interface Base {} interface I extends Base {} " . str_replace('final class Counter', 'final class Counter implements I', self::counter($read)), 'run', VerificationStatus::Unknown, 'Unsupported transition on Base'];
        yield 'class that is not final' => [str_replace('final class', 'class', self::counter($read)), 'run', VerificationStatus::Unknown, 'a subclass that is not analysed may replace its constructor'];
        yield 'compound assignment' => [self::counter("#[\\PHPVerify\\Modifies('\$this')] #[\\PHPVerify\\Ensures('true')] public function run(): int { \$this->n += 1; return 1; }"), 'run', VerificationStatus::Unknown, 'operation safety'];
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
        yield 'static method calling a method by a computed name' => ['public static function run(Counter $c, string $m): void { $c->{$m}(0); }', true];
        yield 'static method calling a constructor callable' => ['public static function run(Counter $c): void { [$c, "__CONSTRUCT"](0); }', true];
        yield 'static method passing a constructor callable' => ['public static function run(Counter $c): void { \call_user_func([$c, "__construct"], 0); }', true];
        yield 'method passing a constructor callable' => ['public function run(): void { \call_user_func([$this, "__construct"], 0); }', true];
        yield 'static method passing a constructor callable in another case' => ['public static function run(Counter $c): void { \call_user_func([$c, "__Construct"], 0); }', true];
        yield 'static method calling a computed function' => ['public static function run(callable $f): void { $f(0); }', true];
        yield 'method returning a reference' => ['public function &run(): int { return $this->n; }', true];
        yield 'static method returning a reference' => ['public static function &run(Counter $c): int { return $c->n; }', true];
        yield 'generator yielding a reference' => ['public function &run(): iterable { yield $this->n; }', true];
        yield 'method returning a reference to a local variable' => ['public function &run(): int { $n = $this->n; return $n; }', false];
        yield 'method iterating over its object by reference' => ['public function run(): void { foreach ($this as &$value) { $value = 0; } }', true];
        yield 'static method iterating over an object by reference' => ['public static function run(Counter $c): void { foreach ($c as &$value) { $value = 0; } }', true];
        yield 'method walking its object' => ['public function run(): void { \array_walk($this, "settype", "string"); }', true];
        yield 'static method wrapping an object in an ArrayObject' => ['public static function run(Counter $c): void { $o = new \ArrayObject($c); $o["\0Counter\0n"] = 0; }', true];
        yield 'static method wrapping an object by a computed class name' => ['public static function run(string $class, Counter $c): void { $o = new $class($c); $o["\0Counter\0n"] = 0; }', true];
        yield 'static method exchanging the object of an ArrayObject' => ['public static function run(\ArrayObject $o, Counter $c): void { $o->exchangeArray($c); }', true];
        yield 'static method wrapping an array' => ['public static function run(): \ArrayIterator { return new \ArrayIterator([1]); }', false];
        yield 'static method creating an object' => ['public static function run(): Counter { return new Counter(0); }', false];
    }

    #[DataProvider('unchangedStates')]
    public function testMethodsWithoutContractMustPermitUnchangedState(string $transition, bool $reported): void
    {
        $source = self::counter('public function run(): int { return $this->n; } public function idle(): void {} public static function make(): Counter { return new Counter(0); }', self::GROWS, $transition);
        $results = $this->verify($source);

        self::assertSame($reported ? ['__construct', 'run', 'idle'] : ['__construct'], array_map(static fn (VerificationResult $result): string => $result->name, $results));
        self::assertSame($reported ? [VerificationStatus::Unknown, VerificationStatus::Unknown] : [], array_map(static fn (VerificationResult $result): VerificationStatus => $result->status, array_slice($results, 1)));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function unchangedStates(): iterable
    {
        yield 'permitted' => ['$this->n <= \PHPVerify\old($this->n) + 1', false];
        yield 'permitted from a final state' => ['\PHPVerify\old($this->n) !== 7 || $this->n === 7', false];
        yield 'every call must change the state' => ['$this->n > \PHPVerify\old($this->n)', true];
        yield 'one state must be left' => ['\PHPVerify\old($this->n) !== 7 || $this->n !== 7', true];
        yield 'undefined for some state' => ['$this->n % \PHPVerify\old($this->n) === 0', true];
        yield 'unsupported' => ['$this->missing >= \PHPVerify\old($this->n)', true];
    }

    public function testUnchangedStateIsDecidedOncePerClassAndUndecidedIsReported(): void
    {
        $source = '<?php ' . self::counter('public function run(): int { return $this->n; } public function idle(): void {}', '$this->n + 777 >= \PHPVerify\old($this->n)');
        $counting = new class ($this->solver()) implements Solver {
            public int $calls = 0;

            public ?SolverResult $answer = null;

            public function __construct(private readonly Solver $solver) {}

            public function check(array $symbols, string $condition): SolverResult
            {
                if (!str_contains($condition, '777')) {
                    return $this->solver->check($symbols, $condition);
                }
                $this->calls++;

                return $this->answer ?? $this->solver->check($symbols, $condition);
            }
        };

        self::assertCount(1, (new SourceVerifier($counting, $this->parser()))->verify($source));
        self::assertSame(1, $counting->calls);

        $counting->answer = new SolverResult(SolverStatus::Unknown, null, 'timeout');
        self::assertCount(3, (new SourceVerifier($counting, $this->parser()))->verify($source));
        self::assertSame(2, $counting->calls);
    }

    public function testUnchangedStateIsJudgedForTheValuesATypeHas(): void
    {
        $source = static fn (string $cases): string => <<<PHP
            enum Status { case Draft; case Paid; case Shipped; }
            #[\\PHPVerify\\Transition('\\PHPVerify\\old(\$this->status) === \\Status::Draft || {$cases}')]
            final class Order { private Status \$status = Status::Draft; public function run(): Status { return \$this->status; } }
            PHP;

        self::assertCount(0, $this->verify($source('$this->status === \Status::Paid || $this->status === \Status::Shipped')));
        self::assertCount(1, $this->verify($source('$this->status === \Status::Paid')));
    }

    public function testConstructorReturningAReferenceToItsPropertyIsReported(): void
    {
        $source = static fn (string $reference): string => "#[\\PHPVerify\\Transition('" . self::GROWS . "')] final class Counter { private int \$n = 0; public function {$reference}__construct() { return \$this->n; } }";

        self::assertCount(1, $this->verify($source('&')));
        self::assertCount(0, $this->verify($source('')));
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
        yield 'own property bound to an existing object' => ['$this->n = &$other->n;', true];
        yield 'constructor callable of an existing object' => ['[$other, "__construct"](null);', true];
        yield 'elements bound by destructuring' => ['[&$item] = $this->list;', true];
        yield 'existing object wrapped in an ArrayObject' => ['$o = new \ArrayObject($other); $o["\0Counter\0n"] = 0;', true];
        yield 'constructor of an existing object' => ['$other?->__construct(null);', true];
    }

    public function testUndecidedTransitionIsUnknown(): void
    {
        $undecided = new class ($this->solver()) implements Solver {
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
        $results = (new SourceVerifier($undecided, $this->parser()))->verify("<?php {$source}");

        self::assertSame(VerificationStatus::Unknown, $results[1]->status);
        self::assertSame('Cannot establish class transition. timeout', $results[1]->message);
        self::assertSame(1, $undecided->calls);
    }

    public function testClassesCanOverrideWhichTransitionsAreSupported(): void
    {
        $restricted = new readonly class ($this->parser(), $this->solver()) extends FunctionVerifier {
            protected function classes(array $nodes, ProjectEvidenceData $outside): ClassRegistry
            {
                return new class ($nodes, contracts: new ContractReader((new ParserFactory())->createForHostVersion())) extends ClassRegistry {
                    protected function assertTransitionSupported(Node\Expr $transition, array $properties): void
                    {
                        throw new UnsupportedException('No transitions here.');
                    }
                };
            }
        };

        self::assertSame('No transitions here.', $this->verify(self::counter(''), $restricted)[0]->message);
    }

    public function testCheckerDecidesWhatTransitionsRequire(): void
    {
        $ignoring = new readonly class ($this->parser(), $this->solver()) extends FunctionVerifier {
            protected function invariants(): InvariantChecker
            {
                return new class (new ExpressionCompiler()) extends InvariantChecker {
                    public function transitions(ExpressionData $receiver, HeapData $heap, string $path = 'true'): array
                    {
                        return [];
                    }
                };
            }
        };
        $source = self::counter("#[\\PHPVerify\\Modifies('\$this')] #[\\PHPVerify\\Ensures('true')] public function run(): int { \$this->n = 0; return 1; }");

        self::assertSame(VerificationStatus::Unknown, $this->verify($source)[1]->status);
        self::assertSame(VerificationStatus::Verified, $this->verify($source, $ignoring)[1]->status);
    }

    public function testBoundedContractSemanticsKeepWhatOneReturnStoresFromAnother(): void
    {
        $bounded = new FunctionVerifier($this->parser(), $this->solver(), contractCompiler: new ContractExpressionCompiler(new BoundedIntegerSemantics()));
        $source = self::counter("#[\\PHPVerify\\Modifies('\$this')] #[\\PHPVerify\\Ensures('true')] public function run(int \$x): int { if (\$x < 9223372036854775807) { if (\$x >= \$this->n) { \$this->n = \$x + 1; } return 1; } \$this->n = 0; return 2; }");

        self::assertStringContainsString('class transition', $this->verify($source, $bounded)[1]->message);
    }

    public function testOtherAttributesCanDeclareTransitions(): void
    {
        $reader = new class ($this->parser()) extends ContractReader {
            protected function attributeKinds(): array
            {
                return ['app\step' => ContractKindEnum::Transition, ...parent::attributeKinds()];
            }
        };
        $source = str_replace('\PHPVerify\Transition', '\App\Step', self::counter("#[\\PHPVerify\\Modifies('\$this')] #[\\PHPVerify\\Ensures('true')] public function run(): int { \$this->n = 0; return 1; }"));

        self::assertSame(VerificationStatus::Verified, $this->verify($source)[1]->status);
        self::assertStringContainsString('class transition', $this->verify($source, new FunctionVerifier($this->parser(), $this->solver(), contracts: $reader))[1]->message);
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
    private function verify(string $source, ?FunctionVerifier $functions = null): array
    {
        return (new SourceVerifier($this->solver(), $this->parser(), $functions))->verify("<?php {$source}");
    }

    private function solver(): Solver
    {
        return new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3');
    }

    private function parser(): Parser
    {
        return (new ParserFactory())->createForHostVersion();
    }
}
