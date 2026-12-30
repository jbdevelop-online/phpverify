<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPVerify\Analysis\Data\ClassModelData;
use PHPVerify\Analysis\Heap\ClassTrustInterface;
use PHPVerify\Analysis\Heap\PropertyWriteScanner;
use PHPVerify\FunctionVerifier;
use PHPVerify\Project\Data\SourceFileData;
use PHPVerify\Solver\Z3Solver;
use PHPVerify\Verification\VerificationScope;
use PHPVerify\SourceVerifier;
use PHPVerify\VerificationResult;
use PHPVerify\VerificationStatus;

/**
 * Constructors, object creation, property initialization, readonly and visibility, and the well-formedness of
 * objects of trusted classes.
 */
final class ConstructorTest extends TestCase
{
    private const string MONEY = <<<'PHP'
        final class Money
        {
            #[\PHPVerify\Requires('$amount >= 0')]
            #[\PHPVerify\Ensures('$this->amount === $amount')]
            public function __construct(public readonly int $amount) {}
        }
        PHP;

    private const string POSITIVE = <<<'PHP'
        #[\PHPVerify\Invariant('$this->n >= 0')]
        final class Positive
        {
            #[\PHPVerify\Requires('$n >= 0')]
            #[\PHPVerify\Ensures('true')]
            public function __construct(private int $n) {}
            #[\PHPVerify\Ensures('$result >= 0')]
            public function get(): int { return $this->n; }
        }
        PHP;

    private const string RESTRICTED = <<<'PHP'
        final class Secret
        {
            public readonly int $v;
            #[\PHPVerify\Ensures('$this->v === 1')]
            private function __construct() { $this->v = 1; }
            #[\PHPVerify\Ensures('$result->v === 1')]
            public static function make(): Secret { return new Secret(); }
        }
        final class Guarded
        {
            public readonly int $v;
            #[\PHPVerify\Ensures('$this->v === 2')]
            protected function __construct() { $this->v = 2; }
        }

        PHP;

    #[DataProvider('constructors')]
    public function testConstructors(string $source, VerificationStatus $expected, ?string $message = null): void
    {
        $result = $this->resultOf($source, '__construct');

        self::assertSame($expected, $result->status, $result->message);
        if ($message !== null) {
            self::assertStringContainsString($message, $result->message);
        }
    }

    /**
     * @return iterable<string, array{string, VerificationStatus, 2?: string}>
     */
    public static function constructors(): iterable
    {
        $verified = VerificationStatus::Verified;
        $disproved = VerificationStatus::Disproved;
        $unknown = VerificationStatus::Unknown;

        yield 'promoted and assigned properties' => [<<<'PHP'
            final class Account
            {
                private int $balance;

                #[\PHPVerify\Requires('$initial >= 0')]
                #[\PHPVerify\Ensures('$this->balance === $initial && $this->owner === $owner')]
                public function __construct(public readonly string $owner, int $initial) { $this->balance = $initial; }
            }
            PHP, $verified];

        yield 'wrong postcondition is disproved' => [<<<'PHP'
            final class Account
            {
                private int $balance;

                #[\PHPVerify\Ensures('$this->balance === $initial + 1')]
                public function __construct(int $initial) { $this->balance = $initial; }
            }
            PHP, $disproved];

        yield 'defaults initialize properties' => [<<<'PHP'
            final class Counter
            {
                private int $count = 0;

                #[\PHPVerify\Ensures('$this->count === 0')]
                public function __construct() {}
            }
            PHP, $verified];

        yield 'every typed property must be initialized' => [<<<'PHP'
            final class Partial
            {
                private int $a;
                private int $b;

                #[\PHPVerify\Ensures('true')]
                public function __construct(int $a) { $this->a = $a; }
            }
            PHP, $unknown, 'Cannot establish property initialization.'];

        yield 'property initialized on one branch only' => [<<<'PHP'
            final class Branchy
            {
                private int $a;

                #[\PHPVerify\Ensures('true')]
                public function __construct(bool $flag) { if ($flag) { $this->a = 1; } }
            }
            PHP, $unknown, 'Cannot establish property initialization.'];

        yield 'readonly property initialized on both branches' => [<<<'PHP'
            final class Both
            {
                public readonly int $a;

                #[\PHPVerify\Ensures('$this->a === 1 || $this->a === 2')]
                public function __construct(bool $flag) { if ($flag) { $this->a = 1; } else { $this->a = 2; } }
            }
            PHP, $verified];

        yield 'readonly property written twice' => [<<<'PHP'
            final class Twice
            {
                public readonly int $a;

                #[\PHPVerify\Ensures('true')]
                public function __construct() { $this->a = 1; $this->a = 2; }
            }
            PHP, $unknown, 'Cannot establish operation safety.'];

        yield 'promoted readonly property written again' => [<<<'PHP'
            final class Again
            {
                #[\PHPVerify\Ensures('true')]
                public function __construct(public readonly int $a) { $this->a = 2; }
            }
            PHP, $unknown, 'Cannot establish operation safety.'];

        yield 'second readonly write on an unreachable path' => [<<<'PHP'
            final class Guarded
            {
                public readonly int $a;

                #[\PHPVerify\Ensures('$this->a === 1')]
                public function __construct(int $x) { $this->a = 1; if ($x !== $x) { $this->a = 2; } }
            }
            PHP, $verified];

        yield 'mutable property may be written twice' => [<<<'PHP'
            final class Mutable
            {
                private int $a;

                #[\PHPVerify\Ensures('$this->a === 2')]
                public function __construct() { $this->a = 1; $this->a = 2; }
            }
            PHP, $verified];

        yield 'reading a property before initializing it' => [<<<'PHP'
            final class Early
            {
                private int $a;

                #[\PHPVerify\Ensures('true')]
                public function __construct() { $this->a = $this->a + 1; }
            }
            PHP, $unknown, 'Cannot establish operation safety.'];

        yield 'reading a property after initializing it' => [<<<'PHP'
            final class Late
            {
                private int $a;
                private int $b;

                #[\PHPVerify\Ensures('$this->b === 2')]
                public function __construct() { $this->a = 1; $this->b = $this->a + 1; }
            }
            PHP, $verified];

        yield 'refinement must hold when the constructor returns' => [<<<'PHP'
            final class Items
            {
                /** @var list<int> */
                private array $items;

                #[\PHPVerify\Ensures('true')]
                public function __construct() { $this->items = ['a' => 1]; }
            }
            PHP, $unknown, 'Cannot establish property refinement.'];

        yield 'refinement established' => [<<<'PHP'
            final class Items
            {
                /** @var list<int> */
                private array $items;

                #[\PHPVerify\Ensures('\count($this->items) === 2')]
                public function __construct() { $this->items = [1, 2]; }
            }
            PHP, $verified];

        yield '$this must not escape' => [<<<'PHP'
            final class Leaky
            {
                public ?Leaky $self = null;

                #[\PHPVerify\Ensures('true')]
                public function __construct() { $this->self = $this; }
            }
            PHP, $unknown, '$this may only be used to access its properties'];

        yield 'writing another object is not supported' => [self::MONEY . <<<'PHP'
            final class Box
            {
                public int $v = 0;

                #[\PHPVerify\Ensures('true')]
                public function __construct(Box $other) { $other->v = 1; }
            }
            PHP, $unknown, 'Cannot establish frame condition.'];

        yield 'value of another type' => [<<<'PHP'
            final class Typed
            {
                private int $a;

                #[\PHPVerify\Ensures('true')]
                public function __construct() { $this->a = 'x'; }
            }
            PHP, $unknown];

        yield 'property write inside a larger expression' => [<<<'PHP'
            final class Nested
            {
                private int $a;

                #[\PHPVerify\Ensures('true')]
                public function __construct() { $b = ($this->a = 1) + 1; }
            }
            PHP, $unknown, 'write the property in its own statement'];

        yield 'explicit return without a value' => [<<<'PHP'
            final class Returning
            {
                private int $a = 0;

                #[\PHPVerify\Ensures('true')]
                public function __construct() { return; }
            }
            PHP, $verified];

        yield 'early return leaving a property uninitialized' => [<<<'PHP'
            final class Returning
            {
                private int $a;

                #[\PHPVerify\Ensures('true')]
                public function __construct(bool $skip) { if ($skip) { return; } $this->a = 1; }
            }
            PHP, $unknown, 'Cannot establish property initialization.'];

        yield 'creating an inner object' => [self::MONEY . <<<'PHP'
            final class Wallet
            {
                public readonly Money $money;

                #[\PHPVerify\Requires('$v >= 0')]
                #[\PHPVerify\Ensures('$this->money->amount === $v')]
                public function __construct(int $v) { $this->money = new Money($v); }
            }
            PHP, $verified];
    }

    #[DataProvider('clients')]
    public function testClients(string $source, string $function, VerificationStatus $expected, ?string $message = null): void
    {
        $result = $this->resultOf(self::MONEY . "\n" . $source, $function);

        self::assertSame($expected, $result->status, $result->message);
        if ($message !== null) {
            self::assertStringContainsString($message, $result->message);
        }
    }

    /**
     * @return iterable<string, array{string, string, VerificationStatus, 3?: string}>
     */
    public static function clients(): iterable
    {
        $verified = VerificationStatus::Verified;
        $disproved = VerificationStatus::Disproved;
        $unknown = VerificationStatus::Unknown;

        yield 'constructor contract describes the new object' => [<<<'PHP'
            #[\PHPVerify\Requires('$v >= 0')]
            #[\PHPVerify\Ensures('$result === $v')]
            function make(int $v): int { $m = new Money($v); return $m->amount; }
            PHP, 'make', $verified];

        yield 'every property of a new object is initialized' => [<<<'PHP'
            final class Two
            {
                public readonly int $b;

                #[\PHPVerify\Ensures('true')]
                public function __construct(public readonly int $a) { $this->b = 0; }
            }
            #[\PHPVerify\Ensures('true')]
            function second(): int { $t = new Two(1); return $t->b; }
            PHP, 'second', $verified];

        yield 'constructor precondition is required' => [<<<'PHP'
            #[\PHPVerify\Ensures('true')]
            function negative(): int { $m = new Money(-1); return 1; }
            PHP, 'negative', $unknown, 'Cannot establish callee precondition.'];

        yield 'new object is distinct from parameters' => [<<<'PHP'
            #[\PHPVerify\Ensures('$result === false')]
            function fresh(Money $p): bool { $m = new Money(1); return $m === $p; }
            PHP, 'fresh', $verified];

        yield 'new objects are distinct from each other' => [<<<'PHP'
            #[\PHPVerify\Ensures('$result === false')]
            function two(): bool { $a = new Money(1); $b = new Money(1); return $a === $b; }
            PHP, 'two', $verified];

        yield 'new object is distinct from objects reachable through properties' => [<<<'PHP'
            final class Holder
            {
                #[\PHPVerify\Ensures('$this->money === $money')]
                public function __construct(public readonly Money $money) {}
            }
            #[\PHPVerify\Ensures('$result === false')]
            function reachable(Holder $h): bool { $m = new Money(1); return $m === $h->money; }
            PHP, 'reachable', $verified];

        yield 'guarded property of a trusted parameter is initialized' => [<<<'PHP'
            #[\PHPVerify\Ensures('$result >= 0')]
            function amountOf(Money $m): int { return $m->amount; }
            PHP, 'amountOf', $unknown, 'Postconditions do not follow'];

        yield 'reading a trusted parameter is safe' => [<<<'PHP'
            #[\PHPVerify\Ensures('$result === $m->amount')]
            function amountOf(Money $m): int { return $m->amount; }
            PHP, 'amountOf', $verified];

        yield 'object reached through a property is well-formed' => [<<<'PHP'
            final class Holder
            {
                #[\PHPVerify\Ensures('$this->money === $money')]
                public function __construct(public readonly Money $money) {}
            }
            #[\PHPVerify\Ensures('$result === $h->money->amount')]
            function inner(Holder $h): int { return $h->money->amount; }
            PHP, 'inner', $verified];

        yield 'constructor arguments may alias' => [<<<'PHP'
            final class Pair
            {
                #[\PHPVerify\Ensures('$this->a === $a && $this->b === $b')]
                public function __construct(public readonly Money $a, public readonly Money $b) {}
            }
            #[\PHPVerify\Ensures('$result === true')]
            function same(Money $m): bool { $p = new Pair($m, $m); return $p->a === $p->b; }
            PHP, 'same', $verified];

        yield 'class without constructor starts from its defaults' => [<<<'PHP'
            final class Box { public int $v = 3; }
            #[\PHPVerify\Ensures('$result === 3')]
            function boxed(): int { $b = new Box(); return $b->v; }
            PHP, 'boxed', $verified];

        yield 'defaults are exact' => [<<<'PHP'
            final class Box { public int $v = 3; }
            #[\PHPVerify\Ensures('$result === 4')]
            function boxed(): int { $b = new Box(); return $b->v; }
            PHP, 'boxed', $disproved];

        yield 'property without default stays uninitialized' => [<<<'PHP'
            final class Box { public int $v; }
            #[\PHPVerify\Ensures('true')]
            function boxed(): int { $b = new Box(); return $b->v; }
            PHP, 'boxed', $unknown, 'Cannot establish operation safety.'];

        yield 'public mutable property of a supplied object stays unknown' => [<<<'PHP'
            final class Box { public int $v = 3; }
            #[\PHPVerify\Ensures('true')]
            function supplied(Box $b): int { return $b->v; }
            PHP, 'supplied', $unknown, 'Cannot establish operation safety.'];

        yield 'unverified constructor is not trusted' => [<<<'PHP'
            final class Loose
            {
                #[\PHPVerify\Ensures('false')]
                public function __construct(public readonly int $a) {}
            }
            #[\PHPVerify\Ensures('true')]
            function create(): int { $l = new Loose(1); return 1; }
            PHP, 'create', $unknown, 'relies on a contract that is not verified'];

        yield 'class with an unverified constructor is not trusted' => [<<<'PHP'
            final class Loose
            {
                #[\PHPVerify\Ensures('false')]
                public function __construct(public readonly int $a) {}
            }
            #[\PHPVerify\Ensures('true')]
            function read(Loose $l): int { return $l->a; }
            PHP, 'read', $unknown, 'Cannot establish operation safety.'];

        yield 'class with a constructor without contract is not trusted' => [<<<'PHP'
            final class Plain
            {
                public function __construct(public readonly int $a) {}
            }
            #[\PHPVerify\Ensures('true')]
            function read(Plain $p): int { return $p->a; }
            PHP, 'read', $unknown, 'Cannot establish operation safety.'];

        yield 'class with a writing method is not trusted' => [<<<'PHP'
            final class Reset
            {
                private int $v = 0;
                public static function clear(Reset $r): void { $r->v = 0; }
                #[\PHPVerify\Ensures('true')]
                public static function read(Reset $r): int { return $r->v; }
            }
            PHP, 'read', $unknown, 'Cannot establish operation safety.'];

        yield 'a new object may be written without a modification target' => [<<<'PHP'
            final class Box { public int $v = 3; }
            #[\PHPVerify\Ensures('$result === 4')]
            function write(): int { $b = new Box(); $b->v = 4; return $b->v; }
            PHP, 'write', $verified];

        yield 'objects created in loops' => [<<<'PHP'
            #[\PHPVerify\Requires('$n >= 0')]
            #[\PHPVerify\Ensures('true')]
            function many(int $n): int
            {
                /** @invariant 0 <= $i && $i <= $n @variant $n - $i */
                for ($i = 0; $i < $n; $i++) { $m = new Money(1); }
                return 1;
            }
            PHP, 'many', $verified];

        yield 'creating an object of an unsupported class' => [<<<'PHP'
            class Open {}
            #[\PHPVerify\Ensures('true')]
            function open(): int { $o = new Open(); return 1; }
            PHP, 'open', $unknown, 'it is not final, and it is not established that no other code extends it'];

        yield 'private constructor from outside its class' => [self::RESTRICTED . <<<'PHP'
            #[\PHPVerify\Ensures('$result === 1')]
            function outside(): int { $s = new Secret(); return $s->v; }
            PHP, 'outside', $unknown, 'Secret::__construct() is private and not accessible here'];

        yield 'protected constructor from outside its class' => [self::RESTRICTED . <<<'PHP'
            #[\PHPVerify\Ensures('$result === 2')]
            function outside(): int { $g = new Guarded(); return $g->v; }
            PHP, 'outside', $unknown, 'Guarded::__construct() is protected and not accessible here'];

        yield 'private constructor from another class' => [self::RESTRICTED . <<<'PHP'
            final class Other
            {
                #[\PHPVerify\Ensures('$result === 1')]
                public static function make(): int { $s = new Secret(); return $s->v; }
            }
            PHP, 'make', $unknown, 'not accessible here'];

        yield 'private constructor through a factory of its class' => [self::RESTRICTED . <<<'PHP'
            #[\PHPVerify\Ensures('$result === 1')]
            function viaFactory(): int { $s = Secret::make(); return $s->v; }
            PHP, 'viaFactory', $verified];

        yield 'factory calling its private constructor' => [self::RESTRICTED, 'make', $verified];

        yield 'constructor arguments must match' => [<<<'PHP'
            #[\PHPVerify\Ensures('true')]
            function wrong(): int { $m = new Money(); return 1; }
            PHP, 'wrong', $unknown, 'must pass exactly 1 argument'];
    }

    /**
     * Runs each constructor in PHP: a verified constructor completes and satisfies its postcondition, and a
     * constructor reported unsafe fails in PHP for some argument.
     */
    #[DataProvider('executions')]
    public function testConstructorsAgreeWithPhp(string $class, string $body, string $ensures, bool $safe): void
    {
        $source = "final class {$class} { public readonly int \$a; private int \$b;\n"
            . "#[\\PHPVerify\\Ensures('" . addslashes($ensures) . "')]\n"
            . "public function __construct(int \$x) { {$body} } }";
        $result = $this->resultOf($source, '__construct');

        // The class bodies are fixed test data; a fresh namespace keeps each run's class distinct.
        $namespace = 'PHPVerifyConstructorRun' . bin2hex(random_bytes(4));
        eval("namespace {$namespace}; final class {$class} { public readonly int \$a; private int \$b; public function __construct(int \$x) { {$body} } public function b(): int { return \$this->b; } }");
        $failures = 0;
        foreach ([-1, 0, 1] as $x) {
            try {
                $object = new ("\\{$namespace}\\{$class}")($x);
                $object->b();
            } catch (\Error) {
                ++$failures;
            }
        }

        if ($safe) {
            self::assertSame(VerificationStatus::Verified, $result->status, $result->message);
            self::assertSame(0, $failures);
        } else {
            self::assertSame(VerificationStatus::Unknown, $result->status, $result->message);
            self::assertGreaterThan(0, $failures);
        }
    }

    /**
     * @return iterable<string, array{string, string, string, bool}>
     */
    public static function executions(): iterable
    {
        yield 'initializes both' => ['Both', '$this->a = $x; $this->b = 1;', '$this->a === $x && $this->b === 1', true];
        yield 'misses a property' => ['Misses', '$this->a = $x;', 'true', false];
        yield 'writes readonly twice' => ['Twice', '$this->a = 1; $this->b = 1; $this->a = $x;', 'true', false];
        yield 'reads before writing' => ['Early', '$this->b = $this->a; $this->a = 1;', 'true', false];
        yield 'initializes on one branch' => ['Branch', 'if ($x > 0) { $this->a = 1; $this->b = 1; }', 'true', false];
    }

    /**
     * Runs the restricted classes in PHP: creation from outside the class fails, and the factory succeeds.
     */
    public function testConstructorVisibilityAgreesWithPhp(): void
    {
        $namespace = 'PHPVerifyVisibilityRun' . bin2hex(random_bytes(4));
        $classes = preg_replace('/#\[[^\n]*\]\n/', '', self::RESTRICTED) ?? self::fail('No classes.');
        // The class bodies are fixed test data; a fresh namespace keeps each run's classes distinct.
        eval("namespace {$namespace}; {$classes}");

        self::assertSame(1, ("\\{$namespace}\\Secret")::make()->v);
        foreach (['Secret', 'Guarded'] as $class) {
            try {
                new ("\\{$namespace}\\{$class}")();
                self::fail("{$class} was created from outside its class.");
            } catch (\Error $error) {
                self::assertStringContainsString("Call to", $error->getMessage());
            }
        }
    }

    public function testTrustPolicyCanBeReplaced(): void
    {
        $parser = (new ParserFactory())->createForHostVersion();
        $solver = new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3');
        $distrustful = new readonly class ($parser, $solver) extends FunctionVerifier {
            protected function classTrust(VerificationScope $scope): ClassTrustInterface
            {
                return new class implements ClassTrustInterface {
                    public function trusts(ClassModelData $class): bool
                    {
                        return false;
                    }
                };
            }
        };
        $source = '<?php ' . self::MONEY . "\n#[\\PHPVerify\\Ensures('\$result === \$m->amount')]\nfunction amountOf(Money \$m): int { return \$m->amount; }";

        $default = (new SourceVerifier($solver, $parser))->verify($source);
        $custom = (new SourceVerifier($solver, $parser, $distrustful))->verify($source);

        self::assertSame(VerificationStatus::Verified, $default[1]->status, $default[1]->message);
        self::assertSame(VerificationStatus::Unknown, $custom[1]->status);
        self::assertStringContainsString('Cannot establish operation safety.', $custom[1]->message);
    }

    #[DataProvider('referenceReturningMethods')]
    public function testClassHandingOutReferencesIsNotTrusted(string $member, bool $trusted): void
    {
        $source = substr(self::POSITIVE, 0, -1) . "{$member} }";

        self::assertSame($trusted ? VerificationStatus::Verified : VerificationStatus::Unknown, $this->resultOf($source, 'get')->status);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function referenceReturningMethods(): iterable
    {
        yield 'value' => ['public function run(): int { return $this->n; }', true];
        yield 'reference' => ['public function &run(): int { return $this->n; }', false];
        yield 'yielded reference' => ['public function &run(): iterable { yield $this->n; }', false];
        yield 'reference to a copy' => ['public function &run(): int { $n = $this->n; return $n; }', true];
    }

    #[DataProvider('codeOutsideTheClass')]
    public function testNoClassIsTrustedWhereCodeMayWalkObjects(string $code, bool $trusted): void
    {
        $result = $this->resultOf(self::POSITIVE . " function set(mixed &\$v): void { \$v = -1; } {$code} " . (str_contains($code, 'namespace') ? '' : 'function hold(Positive $p): array { return [$p]; }'), 'get');

        self::assertSame($trusted ? VerificationStatus::Verified : VerificationStatus::Unknown, $result->status, $result->message);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function codeOutsideTheClass(): iterable
    {
        yield 'function' => ['function tamper(Positive $p): void { \array_walk($p, "set"); }', false];
        yield 'recursive walk' => ['function tamper(Positive $p): void { \array_walk_recursive($p, "set"); }', false];
        yield 'imported under another name' => ['use function array_walk as each; function tamper(Positive $p): void { each($p, "set"); }', false];
        yield 'top-level code' => ['$p = new Positive(1); \array_walk($p, "set");', false];
        yield 'method of another class' => ['class Other { public static function tamper(Positive $p): void { array_walk($p, "set"); } }', false];
        yield 'anonymous class' => ['$o = new class { public function tamper(Positive $p): void { array_walk($p, "set"); } };', false];
        yield 'computed name' => ['function tamper(Positive $p, string $f): void { $f($p, "set"); }', false];
        yield 'computed name with unpacked arguments' => ['function tamper(array $a, string $f): void { $f(...$a); }', false];
        yield 'computed name with named arguments' => ['function tamper(Positive $p, string $f): void { $f(callback: "set", array: $p); }', false];
        yield 'first-class callable' => ['function walker(): \Closure { return \array_walk(...); }', false];
        yield 'callable string' => ['function tamper(Positive $p): void { \array_map("\\\\ARRAY_WALK", [$p], ["set"]); }', false];
        yield 'call_user_func' => ['function tamper(Positive $p, string $f): void { \call_user_func($f, $p, "set"); }', false];
        yield 'call_user_func with unpacked arguments' => ['function tamper(array $a): void { \call_user_func(...$a); }', false];
        yield 'call_user_func_array' => ['function tamper(array $a, string $f): void { \call_user_func_array($f, $a); }', false];
        yield 'call_user_func_array with named arguments' => ['function tamper(Positive $p, string $f): void { \call_user_func_array(args: [$p, "set"], callback: $f); }', false];
        yield 'ArrayObject' => ['function tamper(Positive $p): void { $o = new \ArrayObject($p); $o["\0Positive\0n"] = -1; }', false];
        yield 'ArrayIterator' => ['function tamper(Positive $p): void { $o = new arrayiterator($p); unset($o["\0Positive\0n"]); }', false];
        yield 'imported ArrayObject' => ['use ArrayObject as Bag; function tamper(Positive $p): void { $o = new Bag($p); $o["\0Positive\0n"] = -1; }', false];
        yield 'ArrayObject with named arguments' => ['function tamper(Positive $p): void { new \ArrayObject(flags: 0, array: $p); }', false];
        yield 'ArrayObject with unpacked arguments' => ['function tamper(array $a): void { new \ArrayObject(...$a); }', false];
        yield 'elements of a RecursiveArrayIterator' => ['function tamper(Positive $p): void { $o = (new \RecursiveArrayIterator([$p]))->getChildren(); $o["\0Positive\0n"] = -1; }', false];
        yield 'subclass of ArrayObject' => ['final class Bag extends \ArrayObject {} function tamper(Positive $p): void { $o = new Bag($p); $o["\0Positive\0n"] = -1; }', false];
        yield 'anonymous subclass of ArrayIterator' => ['function tamper(Positive $p): void { $o = new class($p) extends \ArrayIterator {}; $o["\0Positive\0n"] = -1; }', false];
        yield 'exchanged array' => ['function tamper(\ArrayObject $o, Positive $p): void { $o->exchangeArray($p); $o["\0Positive\0n"] = -1; }', false];
        yield 'nullsafe exchanged array' => ['function tamper(?\ArrayObject $o, Positive $p): void { $o?->exchangeArray($p); }', false];
        yield 'exchange as first-class callable' => ['function exchange(\ArrayObject $o): \Closure { return $o->exchangeArray(...); }', false];
        yield 'exchange named by a string' => ['function tamper(\ArrayObject $o, Positive $p): void { \array_map([$o, "exchangeArray"], [$p]); }', false];
        yield 'repeated constructor call' => ['function tamper(\ArrayObject $o, Positive $p): void { $o->__construct($p); }', false];
        yield 'state restored into an ArrayObject' => ['function tamper(\ArrayObject $o, Positive $p): void { $o->__unserialize([0, $p, [], null]); $o["\0Positive\0n"] = -1; }', false];
        yield 'ArrayObject with an unpacked literal' => ['function tamper(Positive $p): void { new \ArrayObject(...[$p]); }', false];
        yield 'property sharing its name with an array parameter' => ['class Items { private iterable $items; public function __construct(array $items) { $this->items = $items; } public function all(): \Iterator { return new \ArrayIterator($this->items); } }', false];
        yield 'class constant naming ArrayObject' => ['function tamper(Positive $p): void { $c = \ArrayObject::class; $o = new $c($p); $o["\0Positive\0n"] = -1; }', false];
        yield 'string naming ArrayObject' => ['function tamper(Positive $p): void { $c = "\\ArrayObject"; $o = new $c($p); $o["\0Positive\0n"] = -1; }', false];
        yield 'property of another type' => ['class Items { private iterable $items = []; public function all(): \Iterator { return new \ArrayIterator($this->items); } }', false];
        yield 'array property of another object' => ['class Items { private array $items = []; public function all(Other $o): \Iterator { return new \ArrayIterator($o->items); } }', false];
        yield 'property of an anonymous class' => ['class Items { private array $items = []; public function all(Positive $p): object { return new class($p) { public function __construct(private Positive $items) {} public function all(): \Iterator { return new \ArrayIterator($this->items); } }; } }', false];
        yield 'iterator over an array property' => ['class Items { private array $items = []; public function getIterator(): \Iterator { return new \ArrayIterator($this->items); } }', true];
        yield 'iterator over a promoted array property' => ['class Items { public function __construct(private array $items) {} public function getIterator(): \Iterator { return new \ArrayIterator($this->items); } }', true];
        yield 'ArrayObject of an array' => ['function apply(array $a): \ArrayObject { $o = new \ArrayObject([], \ArrayObject::ARRAY_AS_PROPS); $o->exchangeArray((array) $a); return new \ArrayObject(); }', true];
        yield 'computed name with one argument' => ['function tamper(Positive $p, string $f): void { $f($p); }', false];
        yield 'computed name with a literal first argument' => ['function apply(string $f, Positive $p): void { $f([1], $p); $f(1, $p); }', true];
        yield 'computed name as first-class callable' => ['function apply(string $f): \Closure { return $f(...); }', true];
        yield 'closure called at once' => ['function apply(Positive $p): void { (function ($a, $b) {})($p, 1); (fn ($a, $b) => 1)($p, 1); }', true];
        yield 'callable of a method' => ['function apply(Positive $p): void { [$p, "get"]($p, 1); \call_user_func([$p, "get"], $p, 1); \call_user_func_array([$p, "get"], [$p]); }', true];
        yield 'callable naming another function' => ['function apply(Positive $p): void { \call_user_func("set", $p, 1); \call_user_func_array("set", [$p]); }', true];
        yield 'callable without arguments' => ['function apply(string $f): void { \call_user_func($f); \call_user_func($f, 1, 2); $f(); }', true];
        yield 'converted object' => ['function tamper(Positive $p): void { \mb_convert_variables("UTF-16BE", "UTF-8", $p); }', false];
        yield 'conversion named by a string' => ['function tamper(Positive $p): void { \call_user_func("mb_convert_variables", "UTF-16BE", "UTF-8", $p); }', false];
        yield 'computed name of a conversion' => ['function tamper(Positive $p, string $f): void { $f("UTF-16BE", "UTF-8", $p); }', false];
        yield 'computed name of a conversion of an array' => ['function tamper(Positive $p, string $f): void { \call_user_func($f, "UTF-16BE", "UTF-8", [$p]); }', false];
        yield 'computed class name' => ['function tamper(Positive $p): void { $c = "Array" . "Object"; $o = new $c($p); $o["\0Positive\0n"] = -1; }', false];
        yield 'class of an object' => ['function tamper(\ArrayObject $a, Positive $p): void { $o = new $a($p); $o["\0Positive\0n"] = -1; }', false];
        yield 'computed class name with an unpacked literal' => ['function tamper(string $c, Positive $p): void { new $c(...[$p]); }', false];
        yield 'computed method name' => ['function tamper(\ArrayObject $o, Positive $p): void { $m = "exchange" . "Array"; $o->$m($p); $o["\0Positive\0n"] = -1; }', false];
        yield 'nullsafe computed method name' => ['function tamper(?\ArrayObject $o, string $m, Positive $p): void { $o?->$m($p); }', false];
        yield 'computed method as first-class callable' => ['function exchange(\ArrayObject $o, string $m): \Closure { return $o->$m(...); }', false];
        yield 'array callable with a computed method' => ['function tamper(\ArrayObject $o, string $m, Positive $p): void { [$o, $m]($p); }', false];
        yield 'array callable with a computed method as first-class callable' => ['function exchange(\ArrayObject $o, string $m): \Closure { return [$o, $m](...); }', false];
        yield 'computed method called by call_user_func' => ['function tamper(\ArrayObject $o, Positive $p): void { \call_user_func([$o, "exchange" . "Array"], $p); }', false];
        yield 'computed method called by call_user_func_array' => ['function tamper(\ArrayObject $o, string $m, array $a): void { \call_user_func_array(args: $a, callback: [$o, $m]); }', false];
        yield 'computed method in a variable' => ['function tamper(\ArrayObject $o, Positive $p): void { $c = [$o, "exchange" . "Array"]; $c($p); $o["\0Positive\0n"] = -1; }', false];
        yield 'computed method in a variable called by call_user_func' => ['function tamper(\ArrayObject $o, Positive $p): void { $c = [$o, "exchange" . "Array"]; \call_user_func($c, $p); }', false];
        yield 'closure of a computed method' => ['function tamper(\ArrayObject $o, Positive $p): void { \Closure::fromCallable([$o, "exchange" . "Array"])($p); }', false];
        yield 'closure invoked by its method' => ['function tamper(\ArrayObject $o, Positive $p): void { \Closure::fromCallable([$o, "exchange" . "Array"])->__invoke($p); }', false];
        yield 'unpacked callable' => ['function tamper(array $c, Positive $p): void { [...$c]($p); }', false];
        yield 'object in an array passed to a callable in a variable' => ['function tamper(callable $c, Positive $p): void { $c([0, $p, [], null]); }', false];
        yield 'object in an array passed to a computed method' => ['function tamper(\ArrayObject $o, Positive $p): void { $m = "__un" . "serialize"; $o->$m([0, $p, [], null]); }', false];
        yield 'object in an array passed to a computed class' => ['function tamper(Positive $p): void { $c = "RecursiveArray" . "Iterator"; $o = (new $c([$p]))->getChildren(); $o["\0Positive\0n"] = -1; }', false];
        yield 'array property passed to a computed class' => ['class Items { private array $items = []; public function run(string $c): object { return new $c($this->items); } }', false];
        yield 'callable in a variable without objects' => ['function apply(callable $c): void { $c(); $c("x"); $c([1, ["a" => 2.5]]); \call_user_func($c, "x"); }', true];
        yield 'computed class name without objects' => ['class Items { public function run(string $c): void { new $c(); new $c("x", 1, [2]); } }', true];
        yield 'computed method name without objects' => ['function apply(\ArrayObject $o, string $m): void { $o->$m(); $o->$m("x", [1]); [$o, $m]("x"); }', true];
        yield 'computed method of the same object' => ['class Items { public function run(string $m, Positive $p): void { $this->$m($p); [$this, $m]($p); } }', true];
        yield 'computed name with literals' => ['function apply(string $f): void { $f("UTF-16BE", "UTF-8", "x"); }', true];
        yield 'other functions' => ['function apply(Positive $p): void { \var_dump($p, 1); }', true];
    }

    public function testWalkInAnotherFileLeavesClassesUntrusted(): void
    {
        $verifier = new SourceVerifier(new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3'));
        $class = new SourceFileData('Positive.php', '<?php ' . self::POSITIVE);
        $walk = new SourceFileData('walk.php', '<?php function tamper(Positive $p): void { array_walk($p, "settype", "string"); }');

        self::assertSame(VerificationStatus::Verified, $verifier->verifyProject([$class])[0]->results[1]->status);
        self::assertSame(VerificationStatus::Unknown, $verifier->verifyProject([$class, $walk])[0]->results[1]->status);
    }

    public function testClassNamedLikeAWrapperInANamespaceIsNone(): void
    {
        $class = new SourceFileData('Positive.php', '<?php ' . self::POSITIVE);
        $other = new SourceFileData('ArrayObject.php', '<?php namespace App; class ArrayObject { public function __construct(object $o) {} } function apply(\Positive $p): object { return new ArrayObject($p); }');

        self::assertSame(VerificationStatus::Verified, (new SourceVerifier(new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3')))->verifyProject([$class, $other])[0]->results[1]->status);
    }

    public function testPhpWalksPrivatePropertiesFromAnyCode(): void
    {
        $namespace = 'PHPVerify\Tests\Walked';
        eval("namespace {$namespace}; " . self::POSITIVE);
        $positive = new ("{$namespace}\\Positive")(1);
        $function = 'array_walk';
        $function($positive, static function (mixed &$value): void { $value = -1; });

        self::assertSame(-1, $positive->get());
    }

    public function testPhpConvertsPrivatePropertiesFromAnyCode(): void
    {
        $namespace = 'PHPVerify\Tests\Converted';
        eval("namespace {$namespace}; final class Letter { public function __construct(private string \$s) {} public function get(): string { return \$this->s; } }");
        $letter = new ("{$namespace}\\Letter")('e');
        mb_convert_variables('UTF-16BE', 'UTF-8', $letter);

        self::assertSame("\0e", $letter->get());
    }

    #[DataProvider('arrayWrappers')]
    public function testPhpWritesPrivatePropertiesThroughArrayWrappers(\Closure $wrap): void
    {
        $namespace = 'PHPVerify\Tests\Wrapped' . hash('crc32b', (string) $this->dataName());
        eval("namespace {$namespace}; " . self::POSITIVE);
        $positive = new ("{$namespace}\\Positive")(1);
        $wrapper = $wrap($positive);
        $wrapper["\0{$namespace}\\Positive\0n"] = -1;

        self::assertSame(-1, $positive->get());
    }

    /**
     * @return iterable<string, array{\Closure(object): \ArrayAccess<string, mixed>}>
     */
    public static function arrayWrappers(): iterable
    {
        yield 'ArrayObject' => [static fn (object $object): \ArrayAccess => new \ArrayObject($object)];
        yield 'ArrayIterator' => [static fn (object $object): \ArrayAccess => new \ArrayIterator($object)];
        yield 'child of a RecursiveArrayIterator' => [static fn (object $object): \ArrayAccess => (new \RecursiveArrayIterator([$object]))->getChildren()];
        yield 'exchanged array' => [static function (object $object): \ArrayAccess {
            $wrapper = new \ArrayObject();
            $wrapper->exchangeArray($object);

            return $wrapper;
        }];
        yield 'computed class' => [static function (object $object): \ArrayAccess {
            $class = 'Array' . 'Object';

            return new $class($object);
        }];
        yield 'class of an object' => [static fn (object $object): \ArrayAccess => new (new \ArrayObject())($object)];
        yield 'computed method' => [static function (object $object): \ArrayAccess {
            $wrapper = new \ArrayObject();
            $method = 'exchange' . 'Array';
            $wrapper->$method($object);

            return $wrapper;
        }];
        yield 'computed method in a variable' => [static function (object $object): \ArrayAccess {
            $wrapper = new \ArrayObject();
            $callable = [$wrapper, 'exchange' . 'Array'];
            $callable($object);

            return $wrapper;
        }];
        yield 'object in an array given to a computed class' => [static function (object $object): \ArrayAccess {
            $class = 'RecursiveArray' . 'Iterator';

            return (new $class([$object]))->getChildren();
        }];
        yield 'restored state' => [static function (object $object): \ArrayAccess {
            $wrapper = new \ArrayObject();
            $wrapper->__unserialize([0, $object, [], null]);

            return $wrapper;
        }];
    }

    #[DataProvider('writingMethods')]
    public function testWriteScannerFindsPropertyWrites(string $body, bool $writes): void
    {
        $nodes = (new ParserFactory())->createForHostVersion()->parse("<?php final class C { public function m(\$o) { {$body} } }") ?? [];
        $method = (new NodeFinder())->findFirstInstanceOf($nodes, Stmt\ClassMethod::class);

        self::assertInstanceOf(Stmt\ClassMethod::class, $method);
        self::assertSame($writes, (new PropertyWriteScanner())->writes($method));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function writingMethods(): iterable
    {
        yield 'read only' => ['return $o->a + $this->b;', false];
        yield 'assignment' => ['$o->a = 1;', true];
        yield 'compound assignment' => ['$this->a += 1;', true];
        yield 'increment' => ['$this->a++;', true];
        yield 'element write' => ['$this->items[] = 1;', true];
        yield 'unset' => ['unset($o->a);', true];
        yield 'reference' => ['$r = &$this->a;', true];
        yield 'by-reference iteration' => ['foreach ($this->items as &$item) {}', true];
        yield 'iteration into a property' => ['foreach ([1] as $this->a) {}', true];
        yield 'destructuring into a property' => ['[$this->a] = [1];', true];
        yield 'property passed to a call' => ['sort($this->items);', true];
        yield 'closure' => ['$f = fn () => 1;', true];
        yield 'eval' => ['eval(\'$this->a = 1;\');', true];
        yield 'include' => ['include \'state.php\';', true];
        yield 'require' => ['require_once \'state.php\';', true];
        yield 'property referenced in an array' => ['$r = [&$this->a]; $r[0] = 1;', true];
        yield 'by-reference iteration over an object' => ['foreach ($o as &$value) {}', true];
        yield 'iteration binding elements by reference' => ['foreach ($o as [[&$value]]) {}', true];
        yield 'iteration by value' => ['foreach ($o as [$value]) {}', false];
        yield 'destructuring binding elements by reference' => ['[[&$value]] = $this->items;', true];
        yield 'destructuring a variable by reference' => ['[&$value] = $o;', false];
        yield 'destructuring by value' => ['[$value] = $this->items;', false];
        yield 'object passed to array_walk' => ['array_walk($o, "f");', true];
        yield 'object passed to array_walk_recursive' => ['\ARRAY_WALK_RECURSIVE($o, "f");', true];
        yield 'object passed to a computed function' => ['$f = "f"; $f($o, "g");', true];
        yield 'object passed to a callable naming array_walk' => ['usort($o, "array_walk");', true];
        yield 'scalar passed to a computed function' => ['$f = "f"; $f(1, "g");', false];
        yield 'variable referenced in an array' => ['$x = 1; $r = [&$x];', false];
    }

    private function resultOf(string $source, string $function): VerificationResult
    {
        $results = (new SourceVerifier(new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3'), (new ParserFactory())->createForHostVersion()))->verify("<?php {$source}");
        $matching = array_values(array_filter($results, static fn (VerificationResult $result): bool => $result->name === $function));

        return $matching[count($matching) - 1] ?? self::fail("No result for {$function}.");
    }
}
