<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPVerify\Analysis\Compiler\ContractExpressionCompiler;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Execution\ExecutionEngine;
use PHPVerify\Analysis\Policy\AnalysisLimitsPolicy;
use PHPVerify\FunctionVerifier;
use PHPVerify\Solver\Z3Solver;
use PHPVerify\SourceVerifier;
use PHPVerify\VerificationResult;
use PHPVerify\VerificationStatus;

require_once __DIR__ . '/ProjectTestCase.php';

/**
 * Calls of verified methods without effects in contracts, which stand for the values the methods return.
 */
final class QueryMethodTest extends ProjectTestCase
{
    private const string ACCOUNT = <<<'PHP'
        <?php
        #[\PHPVerify\Invariant('$this->balance >= 0')]
        final class Account
        {
            #[\PHPVerify\Requires('$balance >= 0')]
            #[\PHPVerify\Ensures('$this->balance === $balance && $this->limit === $limit')]
            public function __construct(private int $balance, private ?int $limit = null) {}

            #[\PHPVerify\Ensures('$result === $this->balance')]
            public function balance(): int { return $this->balance; }

            #[\PHPVerify\Ensures('$result === $this->limit')]
            public function limit(): ?int { return $this->limit; }

            #[\PHPVerify\Requires('$amount > 0')]
            #[\PHPVerify\Ensures('$result === ($this->balance() >= $amount)')]
            public function covers(int $amount): bool { return $this->balance >= $amount; }

            #[\PHPVerify\Requires('$amount > 0')]
            #[\PHPVerify\Ensures('$result === $this->covers($amount)')]
            public function maySpend(int $amount): bool { return $this->covers($amount); }

            #[\PHPVerify\Ensures('$result === 100 / $this->balance()')]
            #[\PHPVerify\Requires('$this->balance() === 4 || $this->balance() === 5')]
            public function share(): int { return intdiv(100, $this->balance); }

            #[\PHPVerify\Ensures('$result === \PHPVerify\old($this->balance)')]
            public function onEntry(): int { return $this->balance; }

            #[\PHPVerify\Ensures('$this->balance === $this->balance && $result >= 0')]
            #[\PHPVerify\Ensures('$this->balance === $this->balance')]
            #[\PHPVerify\Ensures('$result === $result')]
            public function unrelated(): int { return $this->balance; }

            #[\PHPVerify\Ensures('$result === $result')]
            #[\PHPVerify\Ensures('$result === $this->balance')]
            public function twice(): int { return $this->balance; }

            #[\PHPVerify\Ensures('$result >= 0')]
            public function loose(): int { return $this->balance; }

            #[\PHPVerify\Ensures('$result === $this->hidden()')]
            public function shown(): int { return $this->balance; }

            #[\PHPVerify\Ensures('$result === $this->balance')]
            private function hidden(): int { return $this->balance; }

            #[\PHPVerify\Ensures('$result === $this->balance + 1')]
            public function wrong(): int { return $this->balance; }

            #[\PHPVerify\Ensures('$result === $other->balance')]
            public function balanceOf(Account $other): int { return $other->balance; }

            #[\PHPVerify\Requires('$amount > 0 && $this->covers($amount)')]
            #[\PHPVerify\Modifies('$this->balance')]
            #[\PHPVerify\Ensures('$this->balance() === \PHPVerify\old($this->balance()) - $amount && $result === $this->balance()')]
            public function withdraw(int $amount): int { $this->balance = $this->balance - $amount; return $this->balance; }

            #[\PHPVerify\Modifies('$this->balance')]
            #[\PHPVerify\Ensures('$result === 0')]
            public function reset(): int { $this->balance = 0; return 0; }

            #[\PHPVerify\Throws(\DomainException::class)]
            #[\PHPVerify\Ensures('$result === $this->balance')]
            public function strict(): int { if ($this->balance === 7) { throw new \DomainException(); } return $this->balance; }

            #[\PHPVerify\Ensures('$result === $this')]
            public function self(): Account { return $this; }
        }

        PHP;

    #[DataProvider('states')]
    #[DataProvider('preconditions')]
    #[DataProvider('receivers')]
    #[DataProvider('rejected')]
    public function testQueries(string $code, string $name, VerificationStatus $expected, ?string $message = null): void
    {
        $result = $this->resultsOf(['a.php' => self::ACCOUNT . $code])[$name] ?? self::fail("No result of {$name}.");

        self::assertSame($expected, $result->status, $result->message);
        if ($message !== null) {
            self::assertStringContainsString($message, $result->message);
        }
    }

    /**
     * @return iterable<string, array{string, string, VerificationStatus, 3?: string}>
     */
    public static function states(): iterable
    {
        $verified = VerificationStatus::Verified;
        $unknown = VerificationStatus::Unknown;
        $function = static fn (string $ensures, string $body, string $parameters = 'Account $a', string $frame = '$a', string $requires = 'true'): string
            => "#[\\PHPVerify\\Requires('{$requires}')] #[\\PHPVerify\\Modifies('{$frame}')] #[\\PHPVerify\\Ensures('{$ensures}')] function run({$parameters}): int { {$body} }";

        foreach (['__construct', 'balance', 'limit', 'covers', 'maySpend', 'share', 'shown', 'balanceOf', 'withdraw'] as $method) {
            yield "method {$method}" => ['', "Account::{$method}", $verified];
        }
        yield 'state after a change' => [$function('$a->balance() === 0', 'return $a->reset();'), 'run', $unknown, 'Postconditions do not follow'];
        yield 'state after a described change' => [$function('$a->balance() === \PHPVerify\old($a->balance()) - 3', 'return $a->withdraw(3);', requires: '$a->balance() > 3'), 'run', $verified];
        yield 'state on entry is not the current one' => [$function('$a->balance() === \PHPVerify\old($a->balance())', 'return $a->withdraw(3);', requires: '$a->balance() > 3'), 'run', $unknown, 'Postconditions do not follow'];
        yield 'nested query of the state on entry' => [$function('\PHPVerify\old($a->maySpend(4)) === ($a->balance() >= 1)', 'return $a->withdraw(3);', requires: '$a->balance() > 3'), 'run', $verified];
        yield 'result of a query' => [$function('$result === $a->balance()', 'return $a->balance();'), 'run', $verified];
        yield 'aliases see the change' => [$function('$b->balance() === \PHPVerify\old($a->balance()) - 3', 'return $a->withdraw(3);', 'Account $a, Account $b', requires: '$a === $b && $a->balance() > 3'), 'run', $verified];
        yield 'possible aliases may see the change' => [$function('$b->balance() === \PHPVerify\old($b->balance())', 'return $a->withdraw(3);', 'Account $a, Account $b', requires: '$a->balance() > 3'), 'run', $unknown, 'Postconditions do not follow'];
        yield 'distinct objects keep their state' => [$function('$b->balance() === \PHPVerify\old($b->balance())', 'return $a->withdraw(3);', 'Account $a, Account $b', requires: '$a !== $b && $a->balance() > 3'), 'run', $verified];
        yield 'argument read by the query' => [$function('$a->balanceOf($b) === $b->balance()', 'return 1;', 'Account $a, Account $b'), 'run', $verified];
        yield 'object created by the function' => ["#[\\PHPVerify\\Ensures('\$result->balance() === 5 && \$result->limit() === null')] function run(): Account { return new Account(5); }", 'run', $verified];
        yield 'query about its own entry state' => [$function('$a->onEntry() === $a->balance()', 'return $a->withdraw(3);', requires: '$a->balance() > 3'), 'run', $verified];
        yield 'query about its own entry state does not see that of the caller' => [$function('$a->onEntry() === \PHPVerify\old($a->balance())', 'return $a->withdraw(3);', requires: '$a->balance() > 3'), 'run', $unknown, 'Postconditions do not follow'];
        yield 'created object without state does not exist on entry' => ["final class Five { #[\\PHPVerify\\Ensures('\$result === 5')] public function five(): int { return 5; } } #[\\PHPVerify\\Ensures('\\PHPVerify\\old(\$result->five()) === 5')] function run(): Five { return new Five(); }", 'run', $unknown, 'contract well-definedness'];
        yield 'created object without state' => ["final class Five { #[\\PHPVerify\\Ensures('\$result === 5')] public function five(): int { return 5; } } #[\\PHPVerify\\Ensures('\$result->five() === 5')] function run(): Five { return new Five(); }", 'run', $verified];
        yield 'created object has no state on entry' => ["#[\\PHPVerify\\Ensures('\\PHPVerify\\old(\$result->balance()) >= 0')] function run(): Account { return new Account(5); }", 'run', $unknown, 'contract well-definedness'];
        yield 'condition of an exception' => ["#[\\PHPVerify\\Throws(\\DomainException::class, '\$a->balance() < 5')] #[\\PHPVerify\\Ensures('\$a->balance() >= 5')] function run(Account \$a): int { if (\$a->covers(5)) { return 1; } throw new \\DomainException(); }", 'run', $verified];
        yield 'wrong condition of an exception' => ["#[\\PHPVerify\\Throws(\\DomainException::class, '\$a->balance() < 4')] #[\\PHPVerify\\Ensures('true')] function run(Account \$a): int { if (\$a->covers(5)) { return 1; } throw new \\DomainException(); }", 'run', $unknown];
        yield 'loop invariant restating the class invariant' => [$function('$a->balance() === \PHPVerify\old($a->balance()) - $k', '/** @invariant 0 <= $i && $i <= $k && $a->balance >= 0 && $a->balance() === \PHPVerify\old($a->balance()) - $i @variant $k - $i */ for ($i = 0; $i < $k; $i++) { $a->withdraw(1); } return 1;', 'Account $a, int $k', requires: '$k >= 0 && $a->balance() >= $k'), 'run', $verified];
        yield 'loop invariant leaving out the class invariant' => [$function('$a->balance() === \PHPVerify\old($a->balance()) - $k', '/** @invariant 0 <= $i && $i <= $k && $a->balance() === \PHPVerify\old($a->balance()) - $i @variant $k - $i */ for ($i = 0; $i < $k; $i++) { $a->withdraw(1); } return 1;', 'Account $a, int $k', requires: '$k >= 0 && $a->balance() >= $k'), 'run', $verified];
        yield 'contradicted result' => ["#[\\PHPVerify\\Ensures('\$result === \$c->five()')] function run(Five \$c): int { return 6; } final class Five { #[\\PHPVerify\\Ensures('\$result === 5')] public function five(): int { return 5; } }", 'run', VerificationStatus::Disproved];
    }

    /**
     * @return iterable<string, array{string, string, VerificationStatus, 3?: string}>
     */
    public static function preconditions(): iterable
    {
        $undefined = 'contract well-definedness';
        $verified = VerificationStatus::Verified;
        $unknown = VerificationStatus::Unknown;
        $ensures = static fn (string $ensures, string $requires = 'true', string $parameters = 'Account $a, int $k'): string
            => "#[\\PHPVerify\\Requires('{$requires}')] #[\\PHPVerify\\Ensures('{$ensures}')] function run({$parameters}): int { return 1; }";

        yield 'precondition not established' => [$ensures('$a->covers($k) || true'), 'run', $unknown, $undefined];
        yield 'precondition just missed' => [$ensures('$a->covers($k) || true', '$k >= 0'), 'run', $unknown, $undefined];
        yield 'precondition just met' => [$ensures('$a->covers($k) || true', '$k >= 1'), 'run', $verified];
        yield 'guarded call' => [$ensures('$k <= 0 || $a->covers($k) || true'), 'run', $verified];
        yield 'precondition of a nested query' => [$ensures('$a->maySpend($k) || true', '$k >= 0'), 'run', $unknown, $undefined];
        yield 'undefined operation of the query' => [$ensures('$a->share() > 0', '$a->balance() === 3'), 'run', $unknown, $undefined];
        yield 'defined operation of the query' => [$ensures('$a->share() === 25', '$a->balance() === 4'), 'run', $verified];
        yield 'undefined in the precondition' => [$ensures('true', '$a->covers($k)'), 'run', $unknown, $undefined];
        yield 'argument beyond the integers' => [$ensures('$a->covers($k + 1) || true', '$k > 0'), 'run', $unknown, $undefined];
        yield 'argument within the integers' => [$ensures('$a->covers($k + 1) || true', '$k > 0 && $k < 9223372036854775807'), 'run', $verified];
        yield 'undefined receiver' => [$ensures('(4 / $k === 0 ? $a : $a)->balance() >= 0'), 'run', $unknown, $undefined];
        yield 'defined receiver' => [$ensures('(4 / $k === 0 ? $a : $a)->balance() >= 0', '$k === 2'), 'run', $verified];
        yield 'undefined argument' => [$ensures('$a->covers(4 / $k === 0 ? 1 : 2) || true'), 'run', $unknown, $undefined];
        yield 'defined argument' => [$ensures('$a->covers(4 / $k === 0 ? 1 : 2) || true', '$k === 2'), 'run', $verified];
        yield 'argument of another type' => [$ensures('$a->covers(true)'), 'run', $unknown, 'another type'];
        yield 'missing argument' => [$ensures('$a->covers()'), 'run', $unknown, 'exactly 1 argument'];
        yield 'surplus argument' => [$ensures('$a->balance(1) === 1'), 'run', $unknown, 'exactly 0 arguments'];
        yield 'named argument' => [$ensures('$a->covers(amount: 1)'), 'run', $unknown, 'plain and positional'];
        yield 'unpacked argument' => [$ensures('$a->covers(...[1])'), 'run', $unknown, 'plain and positional'];
        yield 'refined array argument' => [self::sizes('non-empty-list<int>'), 'run', $verified];
        yield 'array argument without the refinement' => [self::sizes('list<int>'), 'run', $unknown, $undefined];
        yield 'omitted argument' => ["final class D { #[\\PHPVerify\\Ensures('\$result === \$n * 2')] public function twice(int \$n = 4): int { return \$n === 4 ? 8 : \$this->other(\$n); } #[\\PHPVerify\\Requires('\$n < 1000 && \$n > -1000')] #[\\PHPVerify\\Ensures('\$result === \$n * 2')] public function other(int \$n = 4): int { return \$n * 2; } } #[\\PHPVerify\\Ensures('\$d->other() === 8')] function run(D \$d): int { return 1; }", 'run', $verified];
    }

    /**
     * @return iterable<string, array{string, string, VerificationStatus, 3?: string}>
     */
    public static function receivers(): iterable
    {
        $verified = VerificationStatus::Verified;
        $unknown = VerificationStatus::Unknown;
        $enum = "enum Status: string { case Draft = 'd'; case Paid = 'p'; #[\\PHPVerify\\Ensures('\$result === (\$this === \\Status::Paid)')] public function final(): bool { return \$this === Status::Paid; } #[\\PHPVerify\\Ensures('\$result === (\$this->final() ? null : \\Status::Paid)')] public function next(): ?Status { return \$this === Status::Paid ? null : Status::Paid; } }";

        yield 'enum case' => [$enum, 'Status::next', $verified];
        yield 'enum parameter' => ["{$enum} #[\\PHPVerify\\Requires('!\$s->final()')] #[\\PHPVerify\\Ensures('\$result === \$s->next()')] function run(Status \$s): ?Status { return Status::Paid; }", 'run', $verified];
        $constant = "enum Level { case Low; #[\\PHPVerify\\Ensures('\$result === true')] public function known(): bool { return true; } }";
        yield 'nullable enum' => ["{$constant} #[\\PHPVerify\\Ensures('\$l->known()')] function run(?Level \$l): int { return 1; }", 'run', $unknown, 'contract well-definedness'];
        yield 'guarded nullable enum' => ["{$constant} #[\\PHPVerify\\Ensures('\$l === null || \$l->known()')] function run(?Level \$l): int { return 1; }", 'run', $verified];
        yield 'enum constant' => ["{$enum} #[\\PHPVerify\\Ensures('\$result === \\Status::Draft->final()')] function run(): bool { return false; }", 'run', $verified];
        yield 'nullable receiver' => ["#[\\PHPVerify\\Ensures('\$a->balance() >= 0')] function run(?Account \$a): int { return 1; }", 'run', $unknown, 'contract well-definedness'];
        yield 'guarded nullable receiver' => ["#[\\PHPVerify\\Ensures('\$a === null || \$a->balance() >= 0')] function run(?Account \$a): int { return 1; }", 'run', $verified];
        yield 'private query of its own class' => ['', 'Account::shown', $verified];
        yield 'private query from outside' => ["#[\\PHPVerify\\Ensures('\$a->hidden() >= 0')] function run(Account \$a): int { return 1; }", 'run', $unknown, 'accessible instance method'];
        yield 'private query from outside after a public one that uses it' => ["#[\\PHPVerify\\Ensures('\$a->shown() >= 0 && \$a->hidden() >= 0')] function run(Account \$a): int { return 1; }", 'run', $unknown, 'accessible instance method'];
        yield 'private query inside the contract of a callee' => ["#[\\PHPVerify\\Ensures('\$result === \$a->balance()')] function run(Account \$a): int { return \$a->shown(); }", 'run', $verified];
        $implements = static fn (string $visibility, string $contract): string => "interface Counts { {$contract} public function n(): int; } final class Two implements Counts { #[\\PHPVerify\\Ensures('\$result === 2')] {$visibility} function two(): int { return 2; } #[\\PHPVerify\\Throws(\\DomainException::class)] #[\\PHPVerify\\Ensures('\$result === 2')] public function n(): int { if (\$this->two() === 3) { throw new \\DomainException(); } return 2; } }";
        $clauses = [
            'postcondition' => "#[\\PHPVerify\\Throws(\\DomainException::class)] #[\\PHPVerify\\Ensures('\$result === \$this->two()')]",
            'precondition' => "#[\\PHPVerify\\Throws(\\DomainException::class)] #[\\PHPVerify\\Requires('\$this->two() === 2')] #[\\PHPVerify\\Ensures('true')]",
            'condition of an exception' => "#[\\PHPVerify\\Throws(\\DomainException::class, '\$this->two() === 3')] #[\\PHPVerify\\Ensures('true')]",
        ];
        foreach ($clauses as $clause => $contract) {
            yield "public query in the {$clause} of an interface" => [$implements('public', $contract), 'Two::n', $verified];
            yield "private query in the {$clause} of an interface" => [$implements('private', $contract), 'Two::n', $unknown, 'accessible instance method'];
        }
        yield 'constructor relying on a query that relies on it' => ["final class Late { #[\\PHPVerify\\Ensures('\$this->n() === \$n')] public function __construct(private int \$n) {} #[\\PHPVerify\\Ensures('\$result === \$this->n')] public function n(): int { return \$this->n; } }", 'Late::__construct', $unknown, 'not verified'];
        $refined = static fn (string $first): string => "final class L { /** @var non-empty-list<int> */ private array \$n = [1]; #[\\PHPVerify\\Ensures('true')] public function __construct() { \$this->n = [1]; } #[\\PHPVerify\\Ensures('\$result === true')] public function filled(): bool { return \\count(\$this->n) > 0; } #[\\PHPVerify\\Modifies('\$this')] #[\\PHPVerify\\Ensures('true')] public function mid(): int { \$this->n = {$first}; /** @invariant \$this->filled() && \$i >= 0 @variant 2 - \$i */ for (\$i = 0; \$i < 2; \$i++) {} \$this->n = [1]; return 1; } }";
        yield 'property satisfying its PHPDoc type' => [$refined('[2]'), 'L::mid', $verified];
        yield 'property violating its PHPDoc type' => [$refined('[]'), 'L::mid', $unknown, 'property refinement'];
        yield 'untrusted class' => ["final class Open { private int \$n = 1; public function set(int \$n): void { \$this->n = \$n; } #[\\PHPVerify\\Ensures('\$result === \$this->n')] public function n(): int { return \$this->n; } }", 'Open::n', $unknown];
    }

    /**
     * @return iterable<string, array{string, string, VerificationStatus, 3?: string}>
     */
    public static function rejected(): iterable
    {
        $unknown = VerificationStatus::Unknown;
        $ensures = static fn (string $ensures): string => "#[\\PHPVerify\\Ensures('{$ensures}')] function run(Account \$a): int { return 1; }";

        yield 'method that changes its object' => [$ensures('$a->reset() === 0'), 'run', $unknown, 'reset() in a contract: it declares changes'];
        yield 'method that may throw' => [$ensures('$a->strict() >= 0'), 'run', $unknown, 'strict() in a contract: it may throw'];
        yield 'method returning an object' => [$ensures('$a->self() === $a'), 'run', $unknown, 'self() in a contract: it returns neither a scalar nor an enum'];
        yield 'result not defined exactly' => [$ensures('$a->loose() >= 0'), 'run', $unknown, 'no postcondition of the form $result === expression'];
        yield 'other equations do not define the result' => [$ensures('$a->unrelated() >= 0'), 'run', $unknown, 'no postcondition of the form $result === expression'];
        yield 'equation of the result with itself is passed over' => [$ensures('$a->twice() === $a->balance()'), 'run', VerificationStatus::Verified];
        yield 'method that is not verified' => [$ensures('$a->wrong() >= 0'), 'run', $unknown, 'not verified'];
        yield 'undeclared method' => [$ensures('$a->missing() >= 0'), 'run', $unknown, 'accessible instance method'];
        yield 'method without a contract' => ["final class Plain { public function n(): int { return 1; } } #[\\PHPVerify\\Ensures('\$p->n() === 1')] function run(Plain \$p): int { return 1; }", 'run', $unknown, 'has no contract'];
        yield 'constructor' => [$ensures('$a->__construct(1) === null'), 'run', $unknown, 'accessible instance method'];
        yield 'dynamic method' => [$ensures('$a->{"balance"}() >= 0'), 'run', $unknown, 'Unsupported call'];
        yield 'nullsafe call' => [$ensures('$a?->balance() >= 0'), 'run', $unknown, 'Unsupported call'];
        yield 'callable' => [$ensures('$a->balance(...) === null'), 'run', $unknown, 'Unsupported'];
        yield 'static method' => ["final class S { #[\\PHPVerify\\Ensures('\$result === 1')] public static function one(): int { return 1; } } #[\\PHPVerify\\Ensures('\\S::one() === 1')] function run(): int { return 1; }", 'run', $unknown, 'Unsupported call'];
        yield 'static method through an object' => ["final class S { #[\\PHPVerify\\Ensures('\$result === 1')] public static function one(): int { return 1; } } #[\\PHPVerify\\Ensures('\$s->one() === 1')] function run(S \$s): int { return 1; }", 'run', $unknown, 'accessible instance method'];
        yield 'receiver that is no object' => ["#[\\PHPVerify\\Ensures('\$x->n() === 1')] function run(int \$x): int { return 1; }", 'run', $unknown, 'accessible instance method'];
        yield 'unsupported call that is never evaluated' => [$ensures('true || $a->reset() === 0'), 'run', $unknown, 'never evaluated'];
        yield 'class that is not final' => ["class Base { #[\\PHPVerify\\Ensures('\$result === 1')] public function n(): int { return 1; } } #[\\PHPVerify\\Ensures('\$b->n() === 1')] function run(Base \$b): int { return 1; }", 'run', $unknown, 'it is not final, and it is not established that no other code extends it'];
        yield 'interface' => ["interface Counts { #[\\PHPVerify\\Ensures('\$result === 1')] public function n(): int; } #[\\PHPVerify\\Ensures('\$b->n() === 1')] function run(Counts \$b): int { return 1; }", 'run', $unknown, 'interface types'];
        yield 'method calling itself' => [self::methods(['a' => '$this->a()']), 'Loop::a', $unknown, 'recursive or not yet verified'];
        yield 'method calling itself beside an exact result' => ["final class Loop { #[\\PHPVerify\\Ensures('\$result === 1')] #[\\PHPVerify\\Ensures('\$this->a() === 1')] public function a(): int { return 1; } }", 'Loop::a', $unknown, 'recursive or not yet verified'];
        foreach (['a', 'b', 'c'] as $method) {
            yield "cycle through {$method}" => [self::methods(['a' => '$this->b()', 'b' => '$this->c()', 'c' => '$this->a()']), "Loop::{$method}", $unknown];
        }
        yield 'invariant' => ["#[\\PHPVerify\\Invariant('\$this->n() === 1')] final class Inv { private int \$n = 1; #[\\PHPVerify\\Ensures('\$result === \$this->n')] public function n(): int { return \$this->n; } }", 'Inv::n', $unknown, 'Unsupported invariant'];
        yield 'transition' => ["#[\\PHPVerify\\Transition('\$this->n() === \\PHPVerify\\old(\$this->n())')] final class Inv { private int \$n = 1; #[\\PHPVerify\\Ensures('\$result === \$this->n')] public function n(): int { return \$this->n; } }", 'Inv::n', $unknown, 'Unsupported transition'];
    }

    #[DataProvider('assignments')]
    public function testNoInvariantFollowsFromAQueryThatAssumedIt(string $value, VerificationStatus $expected): void
    {
        $results = $this->resultsOf(['a.php' => <<<PHP
            <?php
            #[\\PHPVerify\\Invariant('\$this->n >= 0')]
            final class Counter
            {
                #[\\PHPVerify\\Requires('\$n >= 0')]
                #[\\PHPVerify\\Ensures('true')]
                public function __construct(private int \$n) {}
                #[\\PHPVerify\\Ensures('\$result === true')]
                public function valid(): bool { return \$this->n >= 0; }
                #[\\PHPVerify\\Modifies('\$this')]
                #[\\PHPVerify\\Ensures('\$this->valid()')]
                public function set(int \$n): int { \$this->n = {$value}; return 1; }
            }
            PHP]);

        self::assertSame($expected, $results['Counter::set']->status, $results['Counter::set']->message);
        self::assertSame($expected, $results['Counter::valid']->status, $results['Counter::valid']->message);
    }

    /**
     * @return iterable<string, array{string, VerificationStatus}>
     */
    public static function assignments(): iterable
    {
        yield 'value satisfying the invariant' => ['3', VerificationStatus::Verified];
        yield 'any value' => ['$n', VerificationStatus::Unknown];
    }

    public function testRevokingAQueryRevokesWhateverUsedIt(): void
    {
        $source = static fn (string $untrusted): string => <<<PHP
            <?php
            final class Box
            {
                #[\\PHPVerify\\Ensures('true')]
                public function __construct(private int \$n) {}
                #[\\PHPVerify\\Ensures('\$result === \$this->n')]
                public function n(): int { return \$this->n; }
                #[\\PHPVerify\\Ensures('\$result === \$this->n() + 0')]
                public function m(): int { return \$this->n; }
                #[\\PHPVerify\\Modifies('\$this')]
                #[\\PHPVerify\\Ensures('{$untrusted}')]
                public function set(int \$n): int { \$this->n = \$n; return 1; }
            }
            #[\\PHPVerify\\Ensures('\$b->m() === \$b->m()')]
            function run(Box \$b): int { return 1; }
            PHP;

        foreach (['true' => VerificationStatus::Verified, 'false' => VerificationStatus::Unknown] as $ensures => $expected) {
            $results = $this->resultsOf(['a.php' => $source($ensures)]);
            foreach (['Box::n', 'Box::m', 'run'] as $name) {
                self::assertSame($expected, $results[$name]->status, "{$name}, {$ensures}: {$results[$name]->message}");
            }
        }
    }

    public function testQueriesOfOtherFilesAreVerifiedFirst(): void
    {
        $caller = "<?php namespace App; #[\\PHPVerify\\Requires('\$a->balance() > 1')] #[\\PHPVerify\\Ensures('\$result === \$a->maySpend(1)')] function run(\\Account \$a): bool { return true; }";

        self::assertSame(VerificationStatus::Verified, $this->resultsOf(['a.php' => $caller, 'b.php' => self::ACCOUNT])['App\run']->status);
    }

    /**
     * Each query uses the previous one twice, while its value stays a short term.
     */
    #[DataProvider('limits')]
    public function testExpansionIsBounded(AnalysisLimitsPolicy $limits, int $count, ?string $exceeded = null): void
    {
        $methods = ['q0' => 'true'];
        for ($index = 1; $index <= $count; ++$index) {
            $previous = '$this->q' . ($index - 1) . '()';
            $methods["q{$index}"] = "({$previous} && {$previous})";
        }
        $solver = new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3');
        $verifier = new SourceVerifier($solver, functions: new FunctionVerifier(
            (new ParserFactory())->createForHostVersion(),
            $solver,
            engine: new ExecutionEngine(new ExpressionCompiler(limits: $limits)),
        ));
        $results = $verifier->verify('<?php ' . self::methods($methods, 'bool', 'true'));

        self::assertSame($exceeded === null ? VerificationStatus::Verified : VerificationStatus::Unknown, $results[$count]->status, $results[$count]->message);
        self::assertSame($exceeded === null ? [] : [$exceeded], array_values(array_unique(array_map(
            static fn (VerificationResult $result): string => $result->message,
            array_filter($results, static fn (VerificationResult $result): bool => $result->status === VerificationStatus::Unknown && !str_contains($result->message, 'relies on')),
        ))));
    }

    /**
     * The third query expands 2 + 4 + 8 calls, nested 3 deep.
     *
     * @return iterable<string, array{AnalysisLimitsPolicy, int, 2?: string}>
     */
    public static function limits(): iterable
    {
        yield 'at the number of expansions' => [new AnalysisLimitsPolicy(queryExpansions: 14), 3];
        yield 'over the number of expansions' => [new AnalysisLimitsPolicy(queryExpansions: 13), 3, 'Query expansion limit exceeded.'];
        yield 'at the depth' => [new AnalysisLimitsPolicy(queryDepth: 3), 3];
        yield 'over the depth' => [new AnalysisLimitsPolicy(queryDepth: 2), 3, 'Query expansion limit exceeded.'];
        yield 'within the accumulated size' => [new AnalysisLimitsPolicy(accumulatedLength: 600000), 8];
        yield 'over the accumulated size' => [new AnalysisLimitsPolicy(accumulatedLength: 300000), 8, 'Accumulated symbolic size limit exceeded.'];
        yield 'default limits stop exponential growth' => [new AnalysisLimitsPolicy(), 14, 'Symbolic expression size limit exceeded.'];
    }

    /**
     * States what PHP returns before and after a call, and each single deviation from it.
     */
    #[DataProvider('accounts')]
    public function testQueriesHaveTheValuesPhpReturns(int $balance, ?int $limit, int $withdrawn, int $amount): void
    {
        $namespace = 'PHPVerify\Tests\Queries' . bin2hex(random_bytes(6));
        eval("namespace {$namespace}; " . substr(self::ACCOUNT, strlen('<?php')));
        $account = new ("{$namespace}\\Account")($balance, $limit);
        $values = static fn (): array => ['balance()' => $account->balance(), 'limit()' => $account->limit(), "maySpend({$amount})" => $account->maySpend($amount), 'shown()' => $account->shown(), 'balanceOf($a)' => $account->balanceOf($account)];
        $before = $values();
        $account->withdraw($withdrawn);
        $source = self::ACCOUNT;
        $expected = [];
        foreach (['\PHPVerify\old($a->%s)' => $before, '$a->%s' => $values()] as $form => $observed) {
            foreach ($observed as $query => $value) {
                foreach (['===' => VerificationStatus::Verified, '!==' => VerificationStatus::Unknown] as $operator => $status) {
                    $name = 'run' . count($expected);
                    $source .= "#[\\PHPVerify\\Requires('\$a->balance() === {$balance} && \$a->limit() === " . var_export($limit, true) . "')] #[\\PHPVerify\\Modifies('\$a')] #[\\PHPVerify\\Ensures('" . sprintf($form, $query) . " {$operator} " . var_export($value, true) . "')] function {$name}(Account \$a): int { return \$a->withdraw({$withdrawn}); }\n";
                    $expected[$name] = $status;
                }
            }
        }

        $results = $this->resultsOf(['a.php' => $source]);

        self::assertCount(20, $expected);
        self::assertSame($expected, array_map(static fn (VerificationResult $result): VerificationStatus => $result->status, array_intersect_key($results, $expected)));
    }

    /**
     * @return iterable<string, array{int, int|null, int, int}>
     */
    public static function accounts(): iterable
    {
        yield 'no limit' => [4, null, 1, 3];
        yield 'emptied' => [4, 1, 4, 1];
        yield 'partly spent' => [5, 2, 2, 3];
        yield 'largest integer' => [PHP_INT_MAX, 3, 1, PHP_INT_MAX];
    }

    public function testQueriesAreUnsupportedWithoutTheirSource(): void
    {
        $this->expectExceptionMessage('is not available here');
        $contract = (new ParserFactory())->createForHostVersion()->parse('<?php $a->n();')[0]->expr;

        (new ContractExpressionCompiler())->compileSideEffectFree($contract, ['a' => new ExpressionData(SortEnum::Int, 'a')]);
    }

    /**
     * Declares a class whose methods return one value by a contract naming the given values.
     *
     * @param array<string, string> $values Value by method name.
     */
    private static function methods(array $values, string $type = 'int', string $returned = '1'): string
    {
        $methods = array_map(static fn (string $name, string $value): string => "#[\\PHPVerify\\Ensures('\$result === {$value}')] public function {$name}(): {$type} { return {$returned}; }", array_keys($values), $values);

        return 'final class Loop { ' . implode(' ', $methods) . ' }';
    }

    private static function sizes(string $type): string
    {
        return <<<PHP
            final class Sizes
            {
                /** @param non-empty-list<int> \$list */
                #[\\PHPVerify\\Ensures('\$result === \\count(\$list)')]
                public function size(array \$list): int { return \count(\$list); }
            }
            /** @param {$type} \$l */
            #[\\PHPVerify\\Ensures('\$s->size(\$l) === \\count(\$l)')]
            function run(Sizes \$s, array \$l): int { return 1; }
            PHP;
    }
}
