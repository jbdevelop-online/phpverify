<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPVerify\CounterexampleKind;
use PHPVerify\Generation\ReachableViolationFinder;
use PHPVerify\Project\Data\SourceFileData;
use PHPVerify\Project\Data\VerifiedDeclarationData;
use PHPVerify\Solver\Z3Solver;
use PHPVerify\SourceVerifier;
use PHPVerify\VerificationResult;
use PHPVerify\VerificationStatus;

require_once __DIR__ . '/ProjectTestCase.php';

/**
 * What a result tells about a failed proof: the operation, its line, PHP values, and whether PHP can reach them.
 */
final class CounterexampleTest extends ProjectTestCase
{
    private const string BOX = <<<'PHP'
        #[\PHPVerify\Invariant('$this->n >= 0')]
        final class Box
        {
            #[\PHPVerify\Requires('$n >= 0')]
            #[\PHPVerify\Ensures('$this->n === $n')]
            public function __construct(public private(set) int $n) {}
            METHOD
        }
        PHP;

    /**
     * @param array<string, string> $inputs Some of the values.
     */
    #[DataProvider('operations')]
    public function testAnUnsafeOperationIsNamedWithItsLineAndValues(string $signature, string $body, string $explanation, int $line, array $inputs): void
    {
        $result = $this->resultsOf(['a' => "<?php\n#[\\PHPVerify\\Ensures('true')]\nfunction f({$signature}): int {\n{$body}\n}"])['f'];

        self::assertSame([VerificationStatus::Unknown, $line, CounterexampleKind::Reachable], [$result->status, $result->causeLine, $result->kind], $result->message);
        self::assertStringStartsWith("Cannot establish operation safety. {$explanation}", $result->message);
        self::assertSame($inputs, array_intersect_key($result->inputs, $inputs));
        self::assertNotNull($result->counterexample);
    }

    /** @return iterable<string, array{string, string, string, int, array<string, string>}> */
    public static function operations(): iterable
    {
        yield 'overflow' => ['int $x', "\$y = 1;\nreturn \$x + \$y;", '`$x + $y`: the result may not fit into an int.', 5, ['$x' => '\PHP_INT_MAX']];
        yield 'innermost operand' => ['int $x', 'return 0 * (7 % $x);', '`7 % $x`: the divisor may be zero.', 4, ['$x' => '0']];
        yield 'operation behind a guard' => ['int $x, int $y', "\$a = \$x !== 0 ? 7 % \$x : 0;\nreturn \$a + 7 % \$y;", '`7 % $y`: the divisor may be zero.', 5, ['$y' => '0']];
        yield 'guard of a conjunction' => ['int $x, int $y', "\$a = \$x !== 0 && 7 % \$x > 1;\nreturn 7 % \$y;", '`7 % $y`: the divisor may be zero.', 5, ['$y' => '0']];
        yield 'compound assignment' => ['int $x', "\$y = 5;\n\$y %= \$x;\nreturn \$y;", '`$y % $x`: the divisor may be zero.', 5, ['$x' => '0']];
        yield 'increment' => ['int $x', "\n\n\$x++; return \$x;", '`$x + 1`: the result may not fit into an int.', 6, ['$x' => '\PHP_INT_MAX']];
        yield 'operation in a branch' => ['int $x, bool $b', "if (\$b) {\n    return -\$x;\n}\nreturn 1;", '`-$x`: the result may not fit into an int.', 5, ['$x' => '\PHP_INT_MIN', '$b' => 'true']];
        yield 'nullable input' => ['?int $x', "if (\$x === null) { return 7 % 0; }\nreturn 1;", '`7 % 0`: the divisor may be zero.', 4, ['$x' => 'null']];
    }

    public function testOtherFailuresNameTheirLine(): void
    {
        $results = $this->resultsOf(['a' => "<?php\n#[\\PHPVerify\\Requires('\$x > 0')]\n#[\\PHPVerify\\Ensures('true')]\nfunction g(int \$x): int { return 1; }\n#[\\PHPVerify\\Ensures('true')]\nfunction f(int \$x): int {\n    \$a = g(4);\n    \$b = g(\$x);\n    return 1;\n}"]);

        self::assertStringStartsWith('Cannot establish callee precondition.', $results['f']->message);
        self::assertSame(8, $results['f']->causeLine);
    }

    public function testTheViolatedPostconditionIsNamed(): void
    {
        $results = $this->resultsOf(['a' => "<?php #[\\PHPVerify\\Ensures('\$result >= \$x')] #[\\PHPVerify\\Ensures('\$result !== 7')] #[\\PHPVerify\\Ensures('\$result > 0 || \$x <= 0')] function f(int \$x): int { return \$x; } #[\\PHPVerify\\Ensures('\$result === 1')] function only(int \$x): int { return \$x; }"]);

        self::assertSame(['Postcondition violated. It is $result !== 7.', ['$x' => '7']], [$results['f']->message, $results['f']->inputs]);
        self::assertSame('Postcondition violated.', $results['only']->message);
    }

    public function testCounterexamplesOfAbstractionsAreSymbolic(): void
    {
        $results = $this->resultsOf(['a' => "<?php #[\\PHPVerify\\Ensures('\$result >= 0')] function zero(): int { return 0; } #[\\PHPVerify\\Ensures('\$result === 0')] function f(int \$x): int { return zero(); } #[\\PHPVerify\\Ensures('\$result === \$x')] function verified(int \$x): int { return \$x; }"]);

        self::assertSame([VerificationStatus::Unknown, CounterexampleKind::Symbolic], [$results['f']->status, $results['f']->kind]);
        self::assertSame([null, []], [$results['verified']->kind, $results['verified']->inputs]);
    }

    /**
     * @param string $method Method with its contract.
     * @param string $failure Boolean PHP expression over `$this` before the call, `$object` after it and `$result`, true when the contract is violated.
     */
    #[DataProvider('faults')]
    public function testAViolationForAnObjectThatExistsIsDisprovedAndHappensInPhp(string $method, string $failure): void
    {
        $namespace = 'PHPVerify\Tests\Reached' . bin2hex(random_bytes(6));
        $source = "namespace {$namespace}; " . str_replace(['METHOD', 'public private(set)'], [$method, 'public'], self::BOX);
        $source = str_replace('public function __construct(public int', 'public function __construct(private int', $source);
        [$before, $after] = $this->refined($source, "{$namespace}\\Box::subject");

        self::assertSame([VerificationStatus::Unknown, CounterexampleKind::Symbolic], [$before->status, $before->kind], $before->message);
        self::assertSame([VerificationStatus::Disproved, CounterexampleKind::Reachable], [$after->status, $after->kind], $after->message);

        eval($source);
        $arguments = array_map(static fn (string $code): mixed => str_starts_with($code, 'new ') ? eval('return (' . preg_replace('/^(new [^(]+\([^()]*\))/', '($1)', $code) . ');') : eval("return {$code};"), $after->inputs);
        $object = $arguments['$this'];
        $old = (fn (): int => $this->n)->call($object);
        unset($arguments['$this']);
        $result = $object->subject(...array_values($arguments));
        self::assertTrue((static fn (int $old, int $n, mixed $result, int $by): bool => eval("return {$failure};"))($old, (fn (): int => $this->n)->call($object), $result, $arguments['$by'] ?? 0), $after->counterexample);
    }

    /** @return iterable<string, array{string, string}> */
    public static function faults(): iterable
    {
        yield 'result for one state' => ["#[\\PHPVerify\\Ensures('\$result === 1')] public function subject(): int { return \$this->n === 777 ? 2 : 1; }", '$result !== 1'];
        yield 'replacement for accumulation' => ["#[\\PHPVerify\\Requires('\$by >= 0 && \$by < 9 && \$this->n < 99')] #[\\PHPVerify\\Modifies('\$this->n')] #[\\PHPVerify\\Ensures('\$this->n === \\PHPVerify\\old(\$this->n) + \$by')] public function subject(int \$by): void { \$this->n = \$by; }", '$n !== $old + $by'];
        yield 'invariant' => ["#[\\PHPVerify\\Modifies('\$this->n')] #[\\PHPVerify\\Ensures('true')] public function subject(): void { \$this->n = \$this->n > 5 ? -1 : 1; }", '$n < 0'];
    }

    public function testAStateOnlyTheFaultyMethodReachesIsFound(): void
    {
        $source = "final class Sum { private int \$n = 0; #[\\PHPVerify\\Ensures('\$this->n === 0')] public function __construct() {} #[\\PHPVerify\\Requires('\$by >= 0 && \$by < 9 && \$this->n >= 0 && \$this->n < 99')] #[\\PHPVerify\\Modifies('\$this->n')] #[\\PHPVerify\\Ensures('\$this->n === \\PHPVerify\\old(\$this->n) + \$by')] public function add(int \$by): void { \$this->n = \$by; } }";
        $result = $this->refined($source, 'Sum::add')[1];

        self::assertSame(VerificationStatus::Disproved, $result->status);
        self::assertSame('new \Sum()->add(3)', $result->inputs['$this']);
    }

    public function testAnOperationFailingForAnObjectThatExistsStaysUnknownButReachable(): void
    {
        [, $result] = $this->refined(str_replace(['METHOD', 'public private(set)'], ["#[\\PHPVerify\\Ensures('\$result > 0')] public function next(): int { return \$this->n + 1; }", 'private'], self::BOX), 'Box::next');

        self::assertSame([VerificationStatus::Unknown, CounterexampleKind::Reachable], [$result->status, $result->kind]);
        self::assertStringContainsString('`$this->n + 1`: the result may not fit into an int.', $result->message);
        self::assertSame(['$this' => 'new \Box(\PHP_INT_MAX)'], $result->inputs);
    }

    public function testAnOverflowIsNotTakenForAViolatedPostcondition(): void
    {
        $source = "final class Total { #[\\PHPVerify\\Ensures('\$this->n === \$n')] public function __construct(private int \$n) {} #[\\PHPVerify\\Ensures('\$result <= 9223372036854775807')] public function next(): int { return \$this->n + 1; } } "
            . "final class Growing { private int \$n = 1; #[\\PHPVerify\\Ensures('\$this->n === 1')] public function __construct() {} #[\\PHPVerify\\Requires('\$by > 0')] #[\\PHPVerify\\Modifies('\$this->n')] #[\\PHPVerify\\Ensures('\$this->n <= 9223372036854775807')] public function grow(int \$by): void { \$this->n = \$this->n + \$by; } }";

        foreach (['Total::next', 'Growing::grow'] as $declaration) {
            $result = $this->refined($source, $declaration)[1];
            self::assertSame([VerificationStatus::Unknown, CounterexampleKind::Reachable], [$result->status, $result->kind], $result->message);
            self::assertStringContainsString('the result may not fit into an int.', $result->message);
        }
    }

    #[DataProvider('unreached')]
    public function testNothingIsConcludedWithoutAnObjectThatExists(string $source): void
    {
        [$before, $after] = $this->refined($source, 'C::f');

        self::assertSame([VerificationStatus::Unknown, CounterexampleKind::Symbolic], [$before->status, $before->kind], $before->message);
        self::assertEquals($before, $after);
    }

    /** @return iterable<string, array{string}> */
    public static function unreached(): iterable
    {
        yield 'state no execution reaches' => ["final class C { private int \$n; #[\\PHPVerify\\Ensures('\$this->n === 1')] public function __construct() { \$this->n = 1; } #[\\PHPVerify\\Ensures('\$result === 1')] public function f(): int { return \$this->n; } }"];
        yield 'constructor that is not verified' => ["final class C { private int \$n; #[\\PHPVerify\\Ensures('\$this->n === 1')] public function __construct() { \$this->n = 2; } #[\\PHPVerify\\Ensures('\$result === 1')] public function f(): int { return \$this->n > 0 ? \$this->n : 1; } }"];
        yield 'callee that allows more than it does' => ["#[\\PHPVerify\\Ensures('\$result >= 0')] function zero(): int { return 0; } final class C { #[\\PHPVerify\\Ensures('\$this->n === \$n')] public function __construct(private int \$n) {} #[\\PHPVerify\\Ensures('\$result === \$this->n')] public function f(): int { return \$this->n - zero() + zero(); } }"];
    }

    /** @return array{VerificationResult, VerificationResult} Result of a declaration before and after the search. */
    private function refined(string $source, string $declaration): array
    {
        $solver = new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3');
        $verifier = new SourceVerifier($solver);
        $project = $verifier->verifiedProject([new SourceFileData('a.php', "<?php {$source}")]);
        $find = static fn (array $files): VerificationResult => array_values(array_filter(array_map(static fn (VerifiedDeclarationData $verified): VerificationResult => $verified->result, $files[0]->declarations), static fn (VerificationResult $result): bool => $result->declaration() === $declaration))[0];

        return [$find($project->files), $find(ReachableViolationFinder::create($verifier, $solver)->refine($project)->files)];
    }
}
