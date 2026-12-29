<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PhpParser\Node\Stmt;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\HeapData;
use PHPVerify\FunctionVerifier;
use PHPVerify\Project\Data\SourceFileData;
use PHPVerify\Project\Data\VerifiedDeclarationData;
use PHPVerify\Solver\Z3Solver;
use PHPVerify\SourceVerifier;
use PHPVerify\Verification\InvariantChecker;
use PHPVerify\Verification\VerificationScope;
use PHPVerify\VerificationResult;
use PHPVerify\VerificationStatus;

/**
 * Class invariants: established by constructors, assumed in visible states, re-established before calls and returns.
 */
final class InvariantTest extends TestCase
{
    public function testRevokedResultsAlsoRevokeTheDefaultsRelyingOnThem(): void
    {
        $solver = new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3');
        $functions = new readonly class((new ParserFactory())->createForHostVersion(), $solver) extends FunctionVerifier {
            public function verify(Stmt\Function_|Stmt\ClassMethod $function, ?VerificationScope $scope = null): VerificationResult
            {
                $read = $scope?->classes()->model('box')->method('read');
                if ($read !== null && $scope->isImplicit($function)) {
                    $scope->depend($function, $read);
                }

                return parent::verify($function, $scope);
            }
        };
        $source = <<<'PHP'
            <?php
            #[\PHPVerify\Invariant('$this->n >= 0')]
            final class Box
            {
                #[\PHPVerify\Requires('$n >= 0')] #[\PHPVerify\Ensures('$this->n === $n')] public function __construct(private int $n) {}
                #[\PHPVerify\Ensures('$result >= 0')] public function read(): int { return $this->n; }
                #[\PHPVerify\Modifies('$this')] #[\PHPVerify\Ensures('true')] public function write(int $n): void { $this->n = $n; }
            }
            #[\PHPVerify\Invariant('$this->n >= 0')]
            final class Plain { private int $n = 0; #[\PHPVerify\Ensures('$result >= 0')] public function n(): int { return $this->n; } }
            #[\PHPVerify\Ensures('$result >= 0')] function rely(Plain $plain): int { return $plain->n(); }
            PHP;
        $results = array_column((new SourceVerifier($solver, functions: $functions))->verify($source), null, 'name');

        self::assertSame(VerificationStatus::Unknown, $results['read']->status, $results['read']->message);
        self::assertSame(VerificationStatus::Unknown, $results['n']->status, $results['n']->message);
        self::assertSame(VerificationStatus::Unknown, $results['rely']->status, $results['rely']->message);
        self::assertSame(['__construct', 'read', 'write', 'n', 'rely'], array_keys($results), 'The constructor of the defaults is not reported.');
    }

    private const string RANGE = <<<'PHP'
        #[\PHPVerify\Invariant('$this->low <= $this->high')]
        final class Range
        {
            private int $low;
            private int $high;

            #[\PHPVerify\Requires('$low <= $high')]
            #[\PHPVerify\Ensures('$this->low === $low && $this->high === $high')]
            public function __construct(int $low, int $high) { $this->low = $low; $this->high = $high; }

            #[\PHPVerify\Ensures('$this->low <= $this->high')]
            public function check(): int { return 1; }

            #[\PHPVerify\Requires('$a <= $b')]
            #[\PHPVerify\Modifies('$this')]
            #[\PHPVerify\Ensures('$this->low === $a && $this->high === $b')]
            public function reset(int $a, int $b): int { $this->low = $b; $this->high = $b; $this->low = $a; return 1; }

            #[\PHPVerify\Modifies('$this')]
            #[\PHPVerify\Ensures('true')]
            public function collapse(): int { $this->low = $this->high; return 1; }
        }
        PHP;

    #[DataProvider('classes')]
    #[DataProvider('loops')]
    public function testInvariants(string $source, string $function, VerificationStatus $expected, ?string $message = null): void
    {
        $result = $this->resultOf($source, $function);

        self::assertSame($expected, $result->status, $result->message);
        if ($message !== null) {
            self::assertStringContainsString($message, $result->message);
        }
    }

    public function testExplorationKeepsTheConditionsThatVerifiedALoop(): void
    {
        $verifier = new SourceVerifier(new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3'));
        $source = [...self::loops()]['loop writing the receiver itself'][0];
        $project = $verifier->verifiedProject([new SourceFileData('src/code.php', "<?php {$source}")]);
        $run = array_values(array_filter($project->files[0]->declarations, static fn (VerifiedDeclarationData $declaration): bool => $declaration->result->name === 'run'))[0];

        self::assertSame(VerificationStatus::Verified, $run->result->status, $run->result->message);
        self::assertFalse($verifier->explore($run, $project)->refinable);
    }

    /**
     * @return iterable<string, array{string, string, VerificationStatus, 3?: string}>
     */
    public static function loops(): iterable
    {
        $verified = VerificationStatus::Verified;
        $unknown = VerificationStatus::Unknown;
        $loop = static fn (string $body, string $invariant = 'true'): string => "\$i = 0; /** @invariant 0 <= \$i && \$i <= \$n && {$invariant} @variant \$n - \$i */ while (\$i < \$n) { {$body} \$i++; } ";
        $function = static fn (string $body, string $parameters = 'Range $r, int $n', string $attributes = "#[\\PHPVerify\\Modifies('\$r')]"): string => self::RANGE . " {$attributes} #[\\PHPVerify\\Requires('\$n >= 0')] #[\\PHPVerify\\Ensures('true')] function run({$parameters}): int { {$body} return 1; }";
        $method = static fn (string $body, string $parameters = 'int $n', string $requires = '$n >= 0'): string => substr(rtrim(self::RANGE), 0, -1) . " #[\\PHPVerify\\Modifies('\$this')] #[\\PHPVerify\\Requires('{$requires}')] #[\\PHPVerify\\Ensures('true')] #[\\PHPVerify\\Throws(\\DomainException::class)] public function run({$parameters}): int { {$body} return 1; } }";
        $create = '#[\PHPVerify\Ensures(\'true\')]';
        $break = '$this->low = 1; $this->high = 0;';
        $repair = '$this->low = 0; $this->high = 0;';

        yield 'calls keep the invariant of a parameter' => [$function($loop('$r->collapse();') . '$r->check();'), 'run', $verified];
        yield 'calls keep the invariant of an alias' => [$function($loop('$r->collapse();') . '$q->check();', 'Range $r, Range $q, int $n'), 'run', $verified];
        yield 'calls keep the invariant of an object created before the loop' => [$function('$r = new Range(1, 2); ' . $loop('$r->collapse();') . '$r->check();', 'int $n', $create), 'run', $verified];
        yield 'calls keep the invariant in nested loops' => [$function($loop('$j = 0; /** @invariant 0 <= $j && $j <= $n && 0 <= $i && $i < $n @variant $n - $j */ while ($j < $n) { $r->collapse(); $j++; }') . '$r->check();'), 'run', $verified];
        yield 'calls keep the invariant of the receiver' => [$method($loop('$this->collapse();') . '$this->check();'), 'run', $verified];
        yield 'receiver broken before a loop with calls' => [$method($break . $loop('new Range(0, 0);') . '$this->check();' . $repair), 'run', $unknown, 'Cannot establish class invariant.'];
        yield 'receiver broken before a loop writing it' => [$method($break . $loop('if ($this->low <= $this->high) { $this->low = $this->high; }') . '$this->check();' . $repair), 'run', $unknown, 'Cannot establish class invariant.'];
        yield 'receiver broken before a loop and repaired after it' => [$method($break . $loop('new Range(0, 0);') . $repair), 'run', $verified];

        yield 'loop writing the receiver itself' => [$method($loop('$this->low = $this->high;') . '$this->check();'), 'run', $verified];
        yield 'loop breaking and repairing the receiver' => [$method($loop($break . $repair) . '$this->check();'), 'run', $verified];
        yield 'loop leaving the receiver broken' => [$method($loop($break) . $repair), 'run', $verified];
        yield 'loop leaving the receiver broken where it is used' => [$method($loop($break) . '$this->check();' . $repair), 'run', $unknown, 'Cannot establish class invariant.'];
        yield 'loop leaving a possible alias of the receiver broken' => [$method($loop($break) . '$q->check();' . $repair, 'Range $q, int $n'), 'run', $unknown, 'Cannot establish class invariant.'];
        yield 'loop leaving the receiver broken beside another object' => [$method($loop($break) . '$q->check();' . $repair, 'Range $q, int $n', '$n >= 0 && $q !== $this'), 'run', $verified];
        yield 'break with a broken receiver' => [$method($loop($break . ' if ($i === 3) { break; } ' . $repair)), 'run', $unknown, 'Cannot establish class invariant.'];
        yield 'exception with a broken receiver' => [$method($loop($break . ' if ($i === 3) { throw new \DomainException(); } ' . $repair)), 'run', $unknown, 'Cannot establish class invariant.'];

        yield 'variable reassigned to objects created in the loop' => [$function($loop('$r = new Range($i, $i);') . '$r->check();', attributes: $create), 'run', $verified];
        yield 'nullable variable reassigned in the loop' => [$function($loop('if ($r === null) { $r = new Range($i, $i); } else { $r->check(); $r = new Range(0, $i); }') . 'if ($r !== null) { $r->check(); }', '?Range $r, int $n', $create), 'run', $verified];
        yield 'variable reassigned to a broken receiver' => [$method('$r = new Range(0, 0); ' . $break . $loop('$r = $this; new Range(0, 0);') . '$r->check();' . $repair), 'run', $unknown, 'Cannot establish class invariant.'];
    }

    /**
     * @return iterable<string, array{string, string, VerificationStatus, 3?: string}>
     */
    public static function classes(): iterable
    {
        $verified = VerificationStatus::Verified;
        $unknown = VerificationStatus::Unknown;

        yield 'constructor establishes the invariant' => [self::RANGE, '__construct', $verified];
        yield 'methods assume the invariant of their receiver' => [self::RANGE, 'check', $verified];
        yield 'invariant may be broken in between' => [self::RANGE, 'reset', $verified];

        yield 'constructor must establish the invariant' => [str_replace("#[\\PHPVerify\\Requires('\$low <= \$high')]", '', self::RANGE), '__construct', VerificationStatus::Disproved, 'Class invariant violated.'];

        yield 'method must re-establish the invariant' => [str_replace('$this->high = $b; $this->low = $a;', '$this->high = $a; $this->low = $b;', str_replace("#[\\PHPVerify\\Ensures('\$this->low === \$a && \$this->high === \$b')]", "#[\\PHPVerify\\Ensures('true')]", self::RANGE)), 'reset', $unknown, 'Cannot establish class invariant.'];

        yield 'calls require the invariant of what they receive' => [str_replace('$this->high = $b; $this->low = $a;', '$this->check(); $this->high = $b; $this->low = $a;', self::RANGE), 'reset', $unknown, 'Cannot establish class invariant.'];

        $counter = static fn (string $members, string $invariant = '$this->n >= 0'): string => "#[\\PHPVerify\\Invariant('{$invariant}')] final class Counter { {$members} "
            . '#[\PHPVerify\Ensures(\'$result >= 0\')] public function n(): int { return $this->n; } '
            . '#[\PHPVerify\Requires(\'$this->n < 9\')] #[\PHPVerify\Modifies(\'$this\')] #[\PHPVerify\Ensures(\'$this->n === \PHPVerify\old($this->n) + 1\')] public function add(): void { ++$this->n; } }';
        yield 'property defaults establish the invariant without a constructor' => [$counter('private int $n = 0;'), 'n', $verified];
        yield 'methods change an object created from its defaults' => [$counter('private int $n = 0;'), 'add', $verified];
        yield 'constant default establishes the invariant' => [$counter('private const int FIRST = 2 + 1; private int $n = self::FIRST;', '$this->n >= 3'), 'n', $verified];
        yield 'defaults of several properties establish the invariant' => [$counter('private int $n = 1; private ?int $limit = null; /** @var list<int> */ private array $seen = [];', '$this->n >= 0 && ($this->limit === null || $this->limit > 0) && \count($this->seen) === 0'), 'n', $verified];
        yield 'property defaults violating the invariant' => [$counter('private int $n = -1;'), 'n', $unknown, 'it has no constructor and its property defaults are not verified: Class invariant violated.'];
        yield 'property without a default under an invariant' => [$counter('private int $n;'), 'n', $unknown, 'it has no constructor initializing every property'];
        yield 'default the analysis cannot evaluate' => [$counter('private int $n = UNKNOWN_LIMIT;'), 'n', $unknown, 'it has no constructor and its property defaults'];
        yield 'constructor without a contract does not count as a default' => [$counter('private int $n = 0; public function __construct() {}'), 'n', $unknown, 'its constructor has no contract'];
        yield 'inherited constructor' => ['class Base { protected function __construct() {} } ' . str_replace('class Counter', 'class Counter extends Base', $counter('private int $n = 0;')), 'n', $unknown, 'class inheritance is not supported'];
        yield 'writing method without a contract costs trust in defaults' => [$counter('private int $n = 0; public function spoil(): void { $this->n = -1; }'), 'n', $unknown, 'method spoil may write properties'];

        yield 'unreachable broken return' => [str_replace('$this->low = $a; return 1;', 'if ($a !== $a) { return 1; } $this->low = $a; return 1;', self::RANGE), 'reset', $verified];

        yield 'constrained properties are written only through $this' => [<<<'PHP'
            #[\PHPVerify\Invariant('$this->n >= 0')]
            final class Natural
            {
                #[\PHPVerify\Requires('$n >= 0')]
                #[\PHPVerify\Ensures('true')]
                public function __construct(private int $n) {}
                #[\PHPVerify\Modifies('$m')]
                #[\PHPVerify\Ensures('true')]
                public static function zero(Natural $m): int { $m->n = 0; return 1; }
            }
            PHP, 'zero', $unknown, 'can only be written through $this'];

        yield 'invariant reading a public mutable property' => [<<<'PHP'
            #[\PHPVerify\Invariant('$this->n >= 0')]
            final class Open
            {
                public int $n = 0;
                #[\PHPVerify\Ensures('true')]
                public function read(): int { return 1; }
            }
            PHP, 'read', $unknown, 'Unsupported invariant'];

        yield 'invariant reading the entry state' => [str_replace("Invariant('\$this->low <= \$this->high')", "Invariant('\$this->low <= \\PHPVerify\\old(\$this->high)')", self::RANGE), 'check', $unknown, 'Unsupported invariant'];

        yield 'invariant over nested mutable state' => [<<<'PHP'
            final class Inner { public int $x = 0; }
            #[\PHPVerify\Invariant('$this->inner->x >= 0')]
            final class Outer
            {
                #[\PHPVerify\Ensures('true')]
                public function __construct(private Inner $inner) {}
            }
            PHP, '__construct', $unknown, 'Unsupported invariant'];

        yield 'invariant reading an object property' => [<<<'PHP'
            final class Inner { public int $x = 0; }
            #[\PHPVerify\Invariant('$this->inner !== null')]
            final class Outer
            {
                #[\PHPVerify\Ensures('true')]
                public function __construct(private ?Inner $inner) {}
            }
            PHP, '__construct', $unknown, 'Unsupported invariant'];

        yield 'constructors with weak contracts establish the invariant' => [<<<'PHP'
            #[\PHPVerify\Invariant('$this->n >= 0')]
            final class Natural
            {
                #[\PHPVerify\Requires('$n >= 0')]
                #[\PHPVerify\Ensures('true')]
                public function __construct(private int $n) {}
                #[\PHPVerify\Ensures('$result >= 0')]
                public function get(): int { return $this->n; }
            }
            #[\PHPVerify\Ensures('$result >= 0')]
            function make(): int { $n = new Natural(5); return $n->get(); }
            PHP, 'make', $verified];

        yield 'invariants of untrusted objects need initialized properties' => [<<<'PHP'
            #[\PHPVerify\Invariant('$this->n === $this->n')]
            final class Weird
            {
                private int $n = 0;
                public function set(): int { $this->n = 1; return 1; }
                #[\PHPVerify\Ensures('true')]
                public static function id(Weird $w): int { return 1; }
            }
            #[\PHPVerify\Ensures('true')]
            function pass(Weird $w): int { return Weird::id($w); }
            PHP, 'pass', $unknown, 'Cannot establish class invariant.'];

        yield 'invariant reading another variable' => [<<<'PHP'
            #[\PHPVerify\Invariant('$x >= 0')]
            final class Strange
            {
                #[\PHPVerify\Ensures('true')]
                public function read(): int { return 1; }
            }
            PHP, 'read', $unknown, 'Unsupported invariant'];

        yield 'invariant calling a method' => [<<<'PHP'
            #[\PHPVerify\Invariant('$this->ok()')]
            final class Strange
            {
                #[\PHPVerify\Ensures('true')]
                public function ok(): bool { return true; }
            }
            PHP, 'ok', $unknown, 'Unsupported invariant'];

        yield 'readonly properties may be constrained' => [<<<'PHP'
            #[\PHPVerify\Invariant('$this->min <= $this->max')]
            final class Bounds
            {
                #[\PHPVerify\Requires('$min <= $max')]
                #[\PHPVerify\Ensures('true')]
                public function __construct(public readonly int $min, public readonly int $max) {}
            }
            #[\PHPVerify\Ensures('$b->min <= $b->max')]
            function ordered(Bounds $b): int { return 1; }
            PHP, 'ordered', $verified];

        yield 'class without constructor is trusted to hold the invariant its defaults establish' => [<<<'PHP'
            #[\PHPVerify\Invariant('$this->n === 0')]
            final class Zero
            {
                private int $n = 0;
                #[\PHPVerify\Ensures('$z->n === 0')]
                public static function read(Zero $z): int { return 1; }
            }
            PHP, 'read', $verified];
    }

    #[DataProvider('clients')]
    public function testClients(string $source, string $function, VerificationStatus $expected, ?string $message = null): void
    {
        $this->testInvariants(self::RANGE . "\n" . $source, $function, $expected, $message);
    }

    /**
     * @return iterable<string, array{string, string, VerificationStatus, 3?: string}>
     */
    public static function clients(): iterable
    {
        $verified = VerificationStatus::Verified;
        $unknown = VerificationStatus::Unknown;

        yield 'supplied objects of trusted classes satisfy the invariant' => [<<<'PHP'
            #[\PHPVerify\Ensures('$r->low <= $r->high')]
            function ordered(Range $r): int { return 1; }
            PHP, 'ordered', $verified];

        yield 'new objects satisfy the invariant' => [<<<'PHP'
            #[\PHPVerify\Ensures('true')]
            function make(): int { $r = new Range(1, 2); return $r->check(); }
            PHP, 'make', $verified];

        yield 'objects keep the invariant after calls' => [<<<'PHP'
            #[\PHPVerify\Requires('$a <= $b')]
            #[\PHPVerify\Modifies('$r')]
            #[\PHPVerify\Ensures('$r->low <= $r->high')]
            function moved(Range $r, int $a, int $b): int { $r->reset($a, $b); return $r->check(); }
            PHP, 'moved', $verified];

        yield 'objects read from properties are not assumed to satisfy it' => [<<<'PHP'
            final class Holder
            {
                #[\PHPVerify\Ensures('$this->range === $range')]
                public function __construct(public readonly Range $range) {}
            }
            #[\PHPVerify\Ensures('$h->range->low <= $h->range->high')]
            function nested(Holder $h): int { return 1; }
            PHP, 'nested', $unknown];

        yield 'calls with weak contracts keep the invariant' => [<<<'PHP'
            #[\PHPVerify\Modifies('$r')]
            #[\PHPVerify\Ensures('true')]
            function collapsed(Range $r): int { $r->collapse(); return $r->check(); }
            PHP, 'collapsed', $verified];

        yield 'returning null needs no invariant' => [<<<'PHP'
            #[\PHPVerify\Ensures('true')]
            function none(): ?Range { return null; }
            PHP, 'none', $verified];

        yield 'nullable objects satisfy it when present' => [<<<'PHP'
            #[\PHPVerify\Ensures('$r === null || $r->low <= $r->high')]
            function maybe(?Range $r): int { return 1; }
            PHP, 'maybe', $verified];
    }

    public function testUntrustedClassesAreNotAssumedToSatisfyTheirInvariant(): void
    {
        $source = str_replace('public function check(): int { return 1; }', 'public function check(): int { return 1; } public function bad(): int { $this->low = 5; return 1; }', self::RANGE)
            . "\n#[\\PHPVerify\\Ensures('\$r->low <= \$r->high')]\nfunction ordered(Range \$r): int { return 1; }";

        self::assertSame(VerificationStatus::Unknown, $this->resultOf($source, 'ordered')->status);
    }

    public function testLoopsKeepNoInvariantOfAnUntrustedClass(): void
    {
        $source = self::RANGE . <<<'PHP'

            #[\PHPVerify\Requires('$n >= 0')]
            #[\PHPVerify\Ensures('$result->low <= $result->high')]
            function run(int $n): Range
            {
                $r = new Range(1, 2);
                $i = 0;
                /** @invariant 0 <= $i && $i <= $n @variant $n - $i */
                while ($i < $n) { $r->reset(0, $i); $i++; }
                return $r;
            }
            PHP;
        $trusted = $this->resultOf($source, 'run');
        $untrusted = $this->resultOf($source . ' function tamper(Range $r): void { array_walk($r, "settype", "string"); }', 'run');

        self::assertSame(VerificationStatus::Verified, $trusted->status, $trusted->message);
        self::assertSame(VerificationStatus::Unknown, $untrusted->status, $untrusted->message);
    }

    /**
     * A method without a contract that changes properties out of the scanner's syntactic sight leaves the class
     * untrusted, so its invariant is not assumed of supplied objects.
     */
    #[DataProvider('hiddenWriters')]
    public function testHiddenWritersLeaveTheClassUntrusted(string $writer): void
    {
        $source = str_replace('public function check(): int { return 1; }', "public function check(): int { return 1; } public function corrupt(): int { {$writer} return 1; }", self::RANGE)
            . "\n#[\\PHPVerify\\Ensures('\$r->low <= \$r->high')]\nfunction ordered(Range \$r): int { return 1; }";
        $result = $this->resultOf($source, 'ordered');

        self::assertSame(VerificationStatus::Unknown, $result->status, $result->message);
    }

    /**
     * Runs the hidden writers in PHP and checks that they break the invariant.
     */
    #[DataProvider('runnableHiddenWriters')]
    public function testHiddenWritersBreakTheInvariantInPhp(string $writer): void
    {
        $namespace = 'PHPVerifyHiddenRun' . bin2hex(random_bytes(4));
        $class = str_replace('public function check(): int { return 1; }', "public function check(): int { return 1; } public function corrupt(): int { {$writer} return 1; }", preg_replace('/#\[[^\n]*\]\n/', '', self::RANGE) ?? self::fail('No class.'));
        // The class body is fixed test data; a fresh namespace keeps each run's class distinct.
        eval("namespace {$namespace}; {$class}");
        $range = new ("\\{$namespace}\\Range")(0, 1);
        $range->corrupt();

        self::assertFalse((fn (): bool => $this->low <= $this->high)->call($range));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function hiddenWriters(): iterable
    {
        yield from self::runnableHiddenWriters();
        yield 'include' => ['include \'corrupt.php\';'];
        yield 'require' => ['require \'corrupt.php\';'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function runnableHiddenWriters(): iterable
    {
        yield 'eval' => ['eval(\'$this->low = 5;\');'];
        yield 'property referenced in an array' => ['$r = [&$this->low]; $r[0] = 5;'];
    }

    /**
     * Runs the range in PHP and checks that its invariant holds after every public operation.
     */
    public function testRangeAgreesWithPhp(): void
    {
        $namespace = 'PHPVerifyInvariantRun' . bin2hex(random_bytes(4));
        $class = preg_replace('/#\[[^\n]*\]\n/', '', self::RANGE) ?? self::fail('No class.');
        // The class body is fixed test data; a fresh namespace keeps each run's class distinct.
        eval("namespace {$namespace}; {$class}");
        $range = "\\{$namespace}\\Range";
        $holds = static fn (object $r): bool => (fn (): bool => $this->low <= $this->high)->call($r);
        foreach ([[-2, 3], [0, 0], [4, 9]] as [$low, $high]) {
            $r = new $range($low, $high);
            self::assertTrue($holds($r));
            $r->reset($high - 1, $high + 1);
            self::assertTrue($holds($r));
        }
    }

    public function testInvariantCheckerCanBeReplaced(): void
    {
        $parser = (new ParserFactory())->createForHostVersion();
        $solver = new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3');
        $ignoring = new readonly class ($parser, $solver) extends FunctionVerifier {
            protected function invariants(): InvariantChecker
            {
                return new class (new ExpressionCompiler()) extends InvariantChecker {
                    public function holds(ExpressionData $value, HeapData $heap, string $path = 'true'): string
                    {
                        return 'true';
                    }
                };
            }
        };
        $source = '<?php ' . str_replace("#[\\PHPVerify\\Requires('\$low <= \$high')]", '', self::RANGE);
        $results = (new SourceVerifier($solver, $parser, $ignoring))->verify($source);

        self::assertSame(VerificationStatus::Verified, $results[0]->status, $results[0]->message);
    }

    private function resultOf(string $source, string $function): VerificationResult
    {
        $results = (new SourceVerifier(new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3'), (new ParserFactory())->createForHostVersion()))->verify("<?php {$source}");
        $matching = array_values(array_filter($results, static fn (VerificationResult $result): bool => $result->name === $function));

        return $matching[count($matching) - 1] ?? self::fail("No result for {$function}.");
    }
}
