<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPVerify\Contract\Data\ClassOutlineData;
use PHPVerify\Contract\Data\ProjectEvidenceData;
use PHPVerify\Project\Data\SourceFileData;
use PHPVerify\Solver\Z3Solver;
use PHPVerify\SourceVerifier;
use PHPVerify\VerificationResult;
use PHPVerify\VerificationStatus;

final class InheritanceTest extends TestCase
{
    private const string TRUE = "#[\\PHPVerify\\Ensures('true')]";

    /** A class whose subclasses inherit private and protected state, and methods using both. */
    private const string ACCOUNT = <<<'PHP'
        class Account
        {
            private int $changes = 0;

            #[\PHPVerify\Requires('$balance >= 0')]
            #[\PHPVerify\Ensures('$this->balance === $balance && $this->changes === 0')]
            public function __construct(protected int $balance) {}

            #[\PHPVerify\Ensures('$result === $this->balance')]
            public function balance(): int { return $this->balance; }

            #[\PHPVerify\Ensures('$result === $this->changes')]
            public function changes(): int { return $this->changes; }

            #[\PHPVerify\Requires('$amount >= 0 && $amount <= 1000 && $this->balance <= 1000000 && $this->changes < 1000')]
            #[\PHPVerify\Modifies('$this')]
            #[\PHPVerify\Ensures('$this->balance >= \PHPVerify\old($this->balance)')]
            public function add(int $amount): void { $this->balance += $amount; $this->changes++; }
        }

        PHP;

    /** @param string|null $message Part of the expected message. */
    #[DataProvider('open')]
    #[DataProvider('state')]
    #[DataProvider('dispatch')]
    #[DataProvider('construction')]
    #[DataProvider('rules')]
    public function testInheritance(string $source, string $declaration, VerificationStatus $expected, ?string $message = null, ?ProjectEvidenceData $outside = null): void
    {
        $result = $this->resultsOf($source, $outside ?? new ProjectEvidenceData())[$declaration] ?? self::fail("No result of {$declaration}.");

        self::assertSame($expected, $result->status, $result->message);
        self::assertStringContainsString($message ?? '', $result->message);
    }

    /** @return iterable<string, array{0: string, 1: string, 2: VerificationStatus, 3?: ?string, 4?: ProjectEvidenceData}> Classes that code outside the source may extend. */
    public static function open(): iterable
    {
        [$verified, $unknown, $disproved] = [VerificationStatus::Verified, VerificationStatus::Unknown, VerificationStatus::Disproved];
        $none = ProjectEvidenceData::none();
        $difference = "#[\\PHPVerify\\Requires('\$a >= 0 && \$b >= 0')] #[\\PHPVerify\\Ensures('\$result === (\$a > \$b ? \$a - \$b : 0)')]";

        yield 'private method that does not use the object' => ["class Service { {$difference} private function diff(int \$a, int \$b): int { return \$a > \$b ? \$a - \$b : 0; } }", 'Service::diff', $verified, null, $none];
        yield 'wrong private method' => ["class Service { {$difference} private function diff(int \$a, int \$b): int { return \$b > \$a ? \$b - \$a : 0; } }", 'Service::diff', $disproved, null, $none];
        yield 'method beside properties that cannot be modelled' => ["class Service { private \$log; public ?Closure \$hook = null; public function __construct(\$log) { \$this->log = \$log; } {$difference} public function diff(int \$a, int \$b): int { return \$a > \$b ? \$a - \$b : 0; } }", 'Service::diff', $verified, null, $none];
        yield 'method of a class extending one that is not declared' => ["class Job extends Vendor\\Job { {$difference} public function diff(int \$a, int \$b): int { return \$a > \$b ? \$a - \$b : 0; } }", 'Job::diff', $verified];
        yield 'method of a class using a trait that is not declared' => ["class Job { use Vendor\\Queued; {$difference} public function diff(int \$a, int \$b): int { return \$a > \$b ? \$a - \$b : 0; } }", 'Job::diff', $verified];
        yield 'private property with a default' => ['class Counter { private int $n = 0; ' . "#[\\PHPVerify\\Requires('\$this->n < 9')] #[\\PHPVerify\\Modifies('\$this->n')] #[\\PHPVerify\\Ensures('\$this->n === \\PHPVerify\\old(\$this->n) + 1')] public function next(): void { \$this->n++; } }", 'Counter::next', $verified, null, $none];
        yield 'private property a subclass may leave uninitialized' => ['class Box { ' . self::TRUE . ' public function __construct(private int $n) {} ' . "#[\\PHPVerify\\Ensures('\$result === \$this->n')] public function n(): int { return \$this->n; } }", 'Box::n', $unknown, 'a subclass that is not analysed may replace its constructor', $none];
        yield 'private property a final constructor initializes' => ['class Box { ' . self::TRUE . ' final public function __construct(private int $n) {} ' . "#[\\PHPVerify\\Ensures('\$result === \$this->n')] public function n(): int { return \$this->n; } }", 'Box::n', $verified, null, $none];
        yield 'protected property a subclass may hook' => ["class Counter { protected int \$n = 0; #[\\PHPVerify\\Ensures('\$result === \$this->n')] public function n(): int { return \$this->n; } }", 'Counter::n', $unknown, 'Counter::$n: it is not final, and it is not established that no other code extends it', $none];
        yield 'protected property of a class known to be extended elsewhere' => ["class Counter { protected int \$n = 0; #[\\PHPVerify\\Ensures('\$result === \$this->n')] public function n(): int { return \$this->n; } }", 'Counter::n', $unknown, 'it is not final, and lib/Step.php, which is not analysed, may extend it', new ProjectEvidenceData(subclasses: ['counter' => [new ClassOutlineData('step', 'lib/Step.php, which is not analysed, may extend it')]])];
        yield 'protected property of a class nothing extends' => ["class Counter { protected int \$n = 0; #[\\PHPVerify\\Ensures('\$result === \$this->n')] public function n(): int { return \$this->n; } }", 'Counter::n', $verified];
        yield 'class that was not searched for' => ["class Counter { protected int \$n = 0; #[\\PHPVerify\\Ensures('\$result === \$this->n')] public function n(): int { return \$this->n; } }", 'Counter::n', $unknown, 'the project was not searched for its subclasses', new ProjectEvidenceData(subclasses: [])];
        yield 'accepted assumptions do not cover subclasses' => ["class Counter { protected int \$n = 0; #[\\PHPVerify\\Ensures('\$result === \$this->n')] public function n(): int { return \$this->n; } }", 'Counter::n', $unknown, 'it is not final', new ProjectEvidenceData(gap: 'nobody looked', accepted: true)];

        $overridable = "class Service { #[\\PHPVerify\\Ensures('\$result === 1')] %s function one(): int { return 1; } #[\\PHPVerify\\Ensures('\$result === 1')] public function run(): int { return \$this->one(); } }";
        yield 'call of a method a subclass may override' => [sprintf($overridable, 'public'), 'Service::run', $unknown, 'a subclass of Service may override it', $none];
        yield 'call of a final method' => [sprintf($overridable, 'final public'), 'Service::run', $verified, null, $none];
        yield 'call of a private method' => [sprintf($overridable, 'private'), 'Service::run', $verified, null, $none];

        $magic = "class Bag { private int \$n = 1; %s #[\\PHPVerify\\Modifies('\$this->n')] #[\\PHPVerify\\Ensures('\$this->n === 2')] public function set(): void { \$this->n = 2; } }";
        yield 'accessor methods do not concern accessible properties' => [sprintf($magic, 'public function __set(string $name, mixed $value): void {}'), 'Bag::set', $verified, null, $none];
        yield 'accessor methods run for properties that are unset' => [sprintf($magic, 'public function __set(string $name, mixed $value): void {} public function drop(): void { unset($this->n); }'), 'Bag::set', $unknown, 'magic method __set is not supported', $none];
        yield 'trait unsetting a property with accessor methods' => ['trait Drops { public function drop(): void { unset($this->n); } } ' . sprintf($magic, 'use Drops; public function __set(string $name, mixed $value): void {}'), 'Bag::set', $unknown, 'Bag::$n', $none];
        yield 'trait that is not declared may declare accessor methods' => [sprintf($magic, 'use Vendor\Drops;'), 'Bag::set', $unknown, 'traits are not supported', $none];
        $outline = static fn (?array $methods, ?array $properties): ProjectEvidenceData => new ProjectEvidenceData(subclasses: ['' => [new ClassOutlineData('lib\sub', 'lib/a.php may extend it', $methods, $properties, $properties === null)], ...array_fill_keys(['box', 'counter', 'item', 'service'], [])]);
        yield 'call of a method no possible subclass has' => [sprintf($overridable, 'public'), 'Service::run', $verified, null, $outline(['two' => true], null)];
        yield 'call of a method a possible subclass has' => [sprintf($overridable, 'public'), 'Service::run', $unknown, 'lib/a.php may extend it', $outline(['one' => true], [])];
        yield 'call of a method a possible subclass may have' => [sprintf($overridable, 'public'), 'Service::run', $unknown, 'lib/a.php may extend it', $outline(null, [])];
        $counter = "class Counter { protected int \$n = 0; #[\\PHPVerify\\Ensures('\$result === \$this->n')] public function n(): int { return \$this->n; } }";
        yield 'protected property no possible subclass names' => [$counter, 'Counter::n', $verified, null, $outline(null, ['m' => true])];
        yield 'promoted property a possible subclass names' => ["class Counter { #[\\PHPVerify\\Ensures('\$this->n === \$n')] final public function __construct(protected int \$n) {} #[\\PHPVerify\\Ensures('\$result === \$this->n')] public function n(): int { return \$this->n; } }", 'Counter::n', $unknown, 'lib/a.php may extend it', $outline([], ['n' => true])];
        yield 'protected property a possible subclass names' => [$counter, 'Counter::n', $unknown, 'lib/a.php may extend it', $outline([], ['n' => true])];
        $box = 'class Box { ' . self::TRUE . ' public function __construct(private int $n) {} ' . "#[\\PHPVerify\\Ensures('\$result === \$this->n')] public function n(): int { return \$this->n; } }";
        yield 'private property initialized by a constructor no possible subclass replaces' => [$box, 'Box::n', $verified, null, $outline([], ['n' => true])];
        yield 'private property initialized by a constructor a possible subclass replaces' => [$box, 'Box::n', $unknown, 'may replace its constructor', $outline(['__construct' => true], [])];
        $abstract = 'abstract class Box { %s public function __construct(private int $n) {} ' . "#[\\PHPVerify\\Ensures('\$result === \$this->n')] public function n(): int { return \$this->n; } }";
        yield 'abstract class whose constructor a possible subclass inherits' => [sprintf($abstract, ''), 'Box::n', $unknown, 'its constructor has no contract', $outline([], [])];
        yield 'object of a class that a possible subclass does not affect' => ['class Item { public int $n = 0; } ' . self::TRUE . ' function f(Item $i): int { return 1; }', 'f', $verified, null, $outline(null, ['m' => true])];
        $overriding = static fn (string $class): array => [$class . ' ' . self::TRUE . ' function f(Item $i): int { return 1; }', 'f'];
        $must = new ProjectEvidenceData(subclasses: ['' => [new ClassOutlineData('lib\sub', 'lib/a.php may extend it', ['run' => true], [], true, 'lib/a.php', ['run' => true], false)], 'item' => [], 'part' => []]);
        yield 'possible subclass overriding a method the class does not have' => [...$overriding('class Item {}'), $verified, null, $must];
        yield 'possible subclass overriding a method of the class' => [...$overriding('class Item { function Run() {} }'), $unknown, 'lib/a.php may extend it', $must];
        yield 'possible subclass overriding a method of a parent' => [...$overriding('class Part { function run() {} } class Item extends Part {}'), $unknown, 'lib/a.php may extend it', $must];
        yield 'possible subclass overriding a method of a known subclass' => [...$overriding('class Item {} class Part extends Item { function run() {} }'), $unknown, 'its subclass Part is not final either, and lib/a.php may extend it', $must];
        $closing = static fn (string $members, string $parent = ''): string => "trait Runs { function go() {} } class Service {$parent} { {$members} #[\PHPVerify\Ensures('\$result === 1')] public function one(): int { return 1; } #[\PHPVerify\Ensures('\$result === 1')] public function two(): int { return \$this->one(); } }";
        $mustReplace = new ProjectEvidenceData(subclasses: ['' => [new ClassOutlineData('lib\sub', 'lib/a.php may extend it', ['one' => true], [], false, 'lib/a.php', ['run' => true], false)], 'service' => []]);
        yield 'call of a method that no loadable subclass replaces' => [$closing(''), 'Service::two', $verified, null, $mustReplace];
        yield 'call of a method that a subclass overriding one of a trait may replace' => [$closing('use Runs { go as run; }'), 'Service::two', $unknown, 'lib/a.php may extend it', $mustReplace];
        yield 'call of a method that a subclass overriding one of an unknown parent may replace' => [$closing('', 'extends Vendor\Service'), 'Service::two', $unknown, 'lib/a.php may extend it', $mustReplace];
        yield 'own parent is no subclass' => ["class Job extends Vendor\\Job { #[\\PHPVerify\\Ensures('\$result === 1')] public function one(): int { return 1; } #[\\PHPVerify\\Ensures('\$result === 1')] public function run(): int { return \$this->one(); } }", 'Job::run', $verified];
        yield 'object of an open class as a parameter' => ['class Item {} ' . self::TRUE . ' function f(Item $i): int { return 1; }', 'f', $unknown, 'it is not final', $none];
        yield 'object of a class nothing extends as a parameter' => ['class Item {} ' . self::TRUE . ' function f(Item $i): int { return 1; }', 'f', $verified];
        $item = static fn (string $code): string => "class Item { public function __construct(public int \$n = 0) {} } {$code} " . self::TRUE . ' function f(Item $i): int { return 1; }';
        $thing = 'class Sub extends Thing { public function __destruct() {} }';
        yield 'subclass under an alias' => [$item("class_alias(Item::class, 'Thing'); {$thing}"), 'f', $unknown, 'may extend it'];
        yield 'subclass under an alias of a computed class' => [$item("class_alias(\$argv[1], 'Thing'); {$thing}"), 'f', $unknown, 'as thing, which nothing in the project declares'];
        yield 'subclass under an alias made by a computed function' => [$item("('class_' . 'alias')(Item::class, 'Thing'); {$thing}"), 'f', $unknown, 'as thing, which nothing in the project declares'];
        yield 'harmless subclass under an alias' => [$item("class_alias(Item::class, 'Thing'); class Sub extends Thing { private int \$m = 1; }"), 'f', $verified];
        yield 'alias that nothing extends' => [$item('class_alias(Item::class, "Thing"); class_alias($argv[1], $argv[2]);'), 'f', $verified];
        yield 'subclass under an alias of another class' => [$item("class Other {} class_alias(Other::class, 'Thing'); {$thing}"), 'f', $verified];
        yield 'anonymous subclass' => ['class Item {} function make(): object { return new class extends Item { public function __destruct() {} }; } ' . self::TRUE . ' function f(Item $i): int { return 1; }', 'f', $unknown, 'under no certain name extends it'];
        yield 'conditional subclass' => ['class Item {} if (PHP_VERSION_ID > 1) { class Sub extends Item {} } ' . self::TRUE . ' function f(Item $i): int { return 1; }', 'f', $unknown, 'under no certain name extends it'];
        yield 'subclass that may be extended elsewhere' => ['class Item {} class Sub extends Item {} ' . self::TRUE . ' function f(Item $i): int { return 1; }', 'f', $unknown, 'its subclass Sub is not final either', new ProjectEvidenceData(subclasses: ['item' => [], 'sub' => [new ClassOutlineData('x', 'x.php, which is not analysed, may extend it')]])];
        yield 'subclass with a destructor' => ['class Item {} final class Sub extends Item { public function __destruct() {} } ' . self::TRUE . ' function f(Item $i): int { return 1; }', 'f', $unknown, '__destruct'];
        yield 'subclass with an unsupported property' => ['class Item {} final class Sub extends Item { public iterable $x; } ' . self::TRUE . ' function f(Item $i): int { return 1; }', 'f', $unknown, 'Unsupported type iterable.'];
    }

    /** @return iterable<string, array{0: string, 1: string, 2: VerificationStatus, 3?: ?string}> Inherited state. */
    public static function state(): iterable
    {
        [$verified, $unknown] = [VerificationStatus::Verified, VerificationStatus::Unknown];
        $savings = self::ACCOUNT . 'final class Savings extends Account { %s }';

        yield 'reading an inherited protected property' => [sprintf($savings, "#[\\PHPVerify\\Ensures('\$result === \$this->balance')] public function read(): int { return \$this->balance; }"), 'Savings::read', $verified];
        yield 'reading an inherited private property' => [sprintf($savings, self::TRUE . ' public function read(): int { return $this->changes; }'), 'Savings::read', $unknown, 'undeclared property Savings::$changes'];
        yield 'calling an inherited method' => [sprintf($savings, "#[\\PHPVerify\\Ensures('\$result === \$this->balance')] public function read(): int { return \$this->balance(); }"), 'Savings::read', $verified];
        yield 'an inherited method changes state the subclass cannot name' => [sprintf($savings, "#[\\PHPVerify\\Requires('\$this->balance <= 10 && \$this->changes() === 0')] #[\\PHPVerify\\Modifies('\$this')] #[\\PHPVerify\\Ensures('\$result === 0')] public function run(): int { \$this->add(1); return \$this->changes(); }"), 'Savings::run', $unknown];
        yield 'an inherited method keeps the own state of a subclass only if its frame says so' => [sprintf($savings, "private int \$own = 1; #[\\PHPVerify\\Requires('\$this->balance <= 10 && \$this->changes() === 0')] #[\\PHPVerify\\Modifies('\$this')] #[\\PHPVerify\\Ensures('\$this->own === \\PHPVerify\\old(\$this->own)')] public function run(): void { \$this->add(1); }"), 'Savings::run', $unknown];

        $same = 'class Base { private int $n = 1; ' . "#[\\PHPVerify\\Ensures('\$result === \$this->n')] public function base(): int { return \$this->n; } #[\\PHPVerify\\Ensures('\$result === \$other->n')] public function of(Child \$other): int { return \$other->n; } } final class Child extends Base { public int \$n = 2; #[\\PHPVerify\\Requires('\$this->base() === 1')] #[\\PHPVerify\\Modifies('\$this->n')] #[\\PHPVerify\\Ensures('\$this->n === 3 && \$this->base() === 1')] public function child(): void { \$this->n = 3; } }";
        yield 'private properties of the same name are separate' => [$same, 'Child::child', $verified];
        yield 'code of the parent reads its own private property of a subclass object' => [$same, 'Base::of', $unknown];

        $redeclared = 'class Base { protected int $n = 1; ' . "#[\\PHPVerify\\Ensures('\$result === \$this->n')] public function n(): int { return \$this->n; } } final class Child extends Base { protected int \$n = 2; #[\\PHPVerify\\Modifies('\$this->n')] #[\\PHPVerify\\Ensures('\$this->n() === 3')] public function set(): void { \$this->n = 3; } } #[\\PHPVerify\\Ensures('\$result === %d')] function f(): int { \$c = new Child(); return \$c->n(); }";
        yield 'redeclared property is the same one' => [sprintf($redeclared, 2), 'Child::set', $verified];
        yield 'default of the redeclaration' => [sprintf($redeclared, 2), 'f', $verified];
        yield 'default of the parent' => [sprintf($redeclared, 1), 'f', $unknown, 'do not follow from the callee contracts'];
        yield 'redeclared readonly property' => ['class Base { public function __construct(protected readonly int $n) {} } final class Child extends Base { protected readonly int $n; ' . self::TRUE . ' public function one(): int { return 1; } }', 'Child::one', $unknown, 'its parent declares it too'];
        yield 'initializing the readonly property of a parent' => ['abstract class Base { protected readonly int $n; } final class Child extends Base { ' . self::TRUE . ' public function __construct() { $this->n = 1; } }', 'Child::__construct', $unknown, 'it is not writable here'];

        $sibling = 'abstract class Base { protected int $n = 1; } final class A extends Base { ' . "#[\\PHPVerify\\Ensures('\$result === \$this->n')] public function n(): int { return \$this->n; } } final class B extends Base { %s }";
        yield 'sibling that reads its own state' => [sprintf($sibling, self::TRUE . ' public function n(): int { return $this->n; }'), 'A::n', $verified];
        yield 'sibling that may unset the shared property' => [sprintf($sibling, 'public function spoil(Base $b): void { unset($b->n); }'), 'A::n', $unknown, 'method B::spoil may write properties'];
        yield 'code of a sibling' => [sprintf($sibling, self::TRUE . ' public function of(A $a): int { return $a->n; }'), 'B::of', $unknown, 'Unsupported access to protected property A::$n'];
        yield 'subclass opening a protected property' => ['class Base { protected int $n = 1; ' . "#[\\PHPVerify\\Ensures('\$result === \$this->n')] public function n(): int { return \$this->n; } } final class Child extends Base { public int \$n = 1; }", 'Base::n', $unknown, 'its subclass Child lets any code write $n'];
        yield 'identity of an object seen as two types' => ['class Base {} final class Child extends Base {} ' . "#[\\PHPVerify\\Ensures('\$result === false')] function same(Base \$a, Child \$b): bool { return \$a === \$b; }", 'same', VerificationStatus::Disproved];
        yield 'subclass object as an argument' => ['class Base { public int $n = 0; } final class Child extends Base {} ' . "#[\\PHPVerify\\Modifies('\$b')] #[\\PHPVerify\\Ensures('\$b->n === 4')] function set(Base \$b): void { \$b->n = 4; } #[\\PHPVerify\\Ensures('\$result === 4')] function run(): int { \$c = new Child(); set(\$c); return \$c->n; }", 'run', $verified];
        yield 'parent object where a subclass is required' => ['class Base {} final class Child extends Base {} ' . self::TRUE . ' function take(Child $c): int { return 1; } ' . self::TRUE . ' function run(Base $b): int { return take($b); }', 'run', $unknown, 'another type'];
        yield 'nullable subclass object as a nullable parent' => ['class Base {} final class Child extends Base {} ' . self::TRUE . ' function take(?Base $c): int { return 1; } ' . "#[\\PHPVerify\\Ensures('\$result === 1 || \$result !== 1')] function run(?Child \$c): int { return take(\$c); }", 'run', $verified];
    }

    /** @return iterable<string, array{0: string, 1: string, 2: VerificationStatus, 3?: ?string}> Calls that a subclass may receive. */
    public static function dispatch(): iterable
    {
        [$verified, $unknown] = [VerificationStatus::Verified, VerificationStatus::Unknown];
        $shape = "%s class Shape { #[\\PHPVerify\\Ensures('\$result >= 0')] public %s function area(): int%s } final class Square extends Shape { %s public function area(): int { return %s; } } #[\\PHPVerify\\Ensures('\$result >= 0')] function measure(Shape \$s): int { return \$s->area(); }";
        $nine = "#[\\PHPVerify\\Ensures('\$result === 9')]";

        yield 'override honouring the contract' => [sprintf($shape, '', '', ' { return 0; }', $nine, '9'), 'measure', $verified];
        yield 'override is checked against the parent' => [sprintf($shape, '', '', ' { return 0; }', "#[\\PHPVerify\\Ensures('\$result === -9')]", '-9'), 'Square::area', $unknown, 'contract compatibility'];
        yield 'override breaking the contract' => [sprintf($shape, '', '', ' { return 0; }', "#[\\PHPVerify\\Ensures('\$result === -9')]", '-9'), 'measure', $unknown, 'Square::area'];
        yield 'override without a contract' => [sprintf($shape, '', '', ' { return 0; }', '', '9'), 'measure', $unknown, 'Square::area has no contract'];
        yield 'abstract method' => [sprintf($shape, 'abstract', 'abstract', ';', $nine, '9'), 'measure', $verified];
        yield 'abstract method with a wrong implementation' => [sprintf($shape, 'abstract', 'abstract', ';', "#[\\PHPVerify\\Ensures('\$result === -9')]", '-9'), 'measure', $unknown];
        yield 'override in a trait' => [str_replace('final class Square extends Shape {', 'trait T { public function area(): int { return -1; } } final class Round extends Shape { use T; } final class Square extends Shape {', sprintf($shape, '', '', ' { return 0; }', $nine, '9')), 'measure', $unknown, 'traits are not supported'];
        yield 'override demanding more' => ["class A { #[\\PHPVerify\\Ensures('true')] public function m(int \$n): int { return 1; } } final class B extends A { #[\\PHPVerify\\Requires('\$n > 0')] #[\\PHPVerify\\Ensures('true')] public function m(int \$n): int { return 1; } }", 'B::m', $unknown, 'parent method m(): the implementation may require more'];
        yield 'override changing more' => ["class A { public int \$n = 0; #[\\PHPVerify\\Ensures('true')] public function m(): int { return 1; } } final class B extends A { #[\\PHPVerify\\Modifies('\$this->n')] #[\\PHPVerify\\Ensures('true')] public function m(): int { \$this->n = 1; return 1; } }", 'B::m', $unknown, 'parent method m()'];
        yield 'override throwing' => ["class A { #[\\PHPVerify\\Ensures('true')] public function m(): int { return 1; } } final class B extends A { #[\\PHPVerify\\Throws(\\LogicException::class)] #[\\PHPVerify\\Ensures('true')] public function m(): int { throw new \\LogicException(); } }", 'B::m', $unknown, 'contract compatibility'];

        $private = "class A { #[\\PHPVerify\\Ensures('\$result === 1')] private function m(): int { return 1; } #[\\PHPVerify\\Ensures('\$result === 1')] public function run(): int { return \$this->m(); } #[\\PHPVerify\\Ensures('\$result === %d')] public function of(B \$b): int { return \$b->m(); } } final class B extends A { #[\\PHPVerify\\Ensures('\$result === 2')] public function m(): int { return 2; } }";
        yield 'private method is not overridden' => [sprintf($private, 1), 'A::run', $verified];
        yield 'code of the parent calls its own private method on a subclass object' => [sprintf($private, 1), 'A::of', $verified];
        yield 'and not the one of the subclass' => [sprintf($private, 2), 'A::of', $unknown, 'do not follow from the callee contracts'];

        $parent = "class A { protected int \$n = 0; #[\\PHPVerify\\Modifies('\$this->n')] #[\\PHPVerify\\Ensures('\$this->n === 1')] public function set(): void { \$this->n = 1; } } final class B extends A { #[\\PHPVerify\\Modifies('\$this->n')] #[\\PHPVerify\\Ensures('\$this->n === 1')] public function set(): void { %s } }";
        yield 'parent method' => [sprintf($parent, 'parent::set();'), 'B::set', $verified];
        yield 'forgotten parent method' => [sprintf($parent, ''), 'B::set', $unknown, 'contract compatibility'];
        yield 'parent method in a static method' => ["class A { #[\\PHPVerify\\Ensures('true')] public function m(): int { return 1; } } final class B extends A { #[\\PHPVerify\\Ensures('true')] public static function s(): int { return parent::m(); } }", 'B::s', $unknown, 'Unsupported call to parent::m()'];
        yield 'private parent method' => ["class A { #[\\PHPVerify\\Ensures('true')] private function m(): int { return 1; } } final class B extends A { #[\\PHPVerify\\Ensures('true')] public function s(): int { return parent::m(); } }", 'B::s', $unknown, 'Unsupported call to parent::m()'];
    }

    /** @return iterable<string, array{0: string, 1: string, 2: VerificationStatus, 3?: ?string}> Construction of subclass objects. */
    public static function construction(): iterable
    {
        [$verified, $unknown, $disproved] = [VerificationStatus::Verified, VerificationStatus::Unknown, VerificationStatus::Disproved];
        $child = self::ACCOUNT . "final class Savings extends Account { private int \$rate = 1; %s } #[\\PHPVerify\\Ensures('\$result === %d')] function f(): int { \$s = new Savings(%d); return \$s->balance(); }";
        $calls = "#[\\PHPVerify\\Requires('\$b >= 0')] #[\\PHPVerify\\Ensures('\$this->balance === \$b && \$this->rate === %d')] public function __construct(int \$b) { %s }";

        yield 'inherited constructor' => [sprintf($child, '', 5, 5), 'f', $verified];
        yield 'wrong result of an inherited constructor' => [sprintf($child, '', 6, 5), 'f', $unknown, 'do not follow from the callee contracts'];
        yield 'precondition of an inherited constructor' => [sprintf($child, '', -5, -5), 'f', $unknown];
        yield 'parent constructor' => [sprintf($child, sprintf($calls, 2, 'parent::__construct($b); $this->rate = 2;'), 5, 5), 'f', $verified];
        yield 'own properties survive the parent constructor' => [sprintf($child, sprintf($calls, 2, '$this->rate = 2; parent::__construct($b);'), 5, 5), 'Savings::__construct', $verified];
        yield 'constructor that does not call its parent' => [sprintf($child, sprintf($calls, 1, '$this->balance = $b;'), 5, 5), 'Savings::__construct', $verified];
        yield 'constructor that leaves inherited state uninitialized' => [sprintf($child, sprintf(str_replace('$this->balance === $b && ', '', $calls), 1, ''), 5, 5), 'Savings::__construct', $unknown, 'property initialization'];
        yield 'state written before the parent constructor' => ['class A { protected int $n = 0; ' . "#[\\PHPVerify\\Ensures('\$this->n === 0')] public function __construct() {} } final class B extends A { #[\\PHPVerify\\Ensures('\$this->n === 0')] public function __construct() { \$this->n = 7; parent::__construct(); } }", 'B::__construct', $unknown];
        yield 'changed default under an inherited constructor' => ['class A { protected int $n = 0; ' . "#[\\PHPVerify\\Ensures('\$this->n === 0')] public function __construct() {} } final class B extends A { protected int \$n = 7; } #[\\PHPVerify\\Ensures('true')] function f(): int { \$b = new B(); return 1; }", 'f', $unknown, 'B::__construct'];
        yield 'parent constructor without a contract' => ['class A { public function __construct() {} } final class B extends A { ' . self::TRUE . ' public function __construct() { parent::__construct(); } }', 'B::__construct', $unknown, 'has no contract'];
        yield 'parent constructor outside a constructor' => ['class A { ' . self::TRUE . ' public function __construct() {} } final class B extends A { ' . self::TRUE . ' public function again(): void { parent::__construct(); } }', 'B::again', $unknown, 'only a constructor may call it'];
        yield 'other parent method in a constructor' => ['class A { ' . self::TRUE . ' public function m(): void {} } final class B extends A { ' . self::TRUE . ' public function __construct() { parent::m(); } }', 'B::__construct', $unknown, 'still being constructed'];
        yield 'exception of the parent constructor' => ['class A { protected int $n = 0; ' . "#[\\PHPVerify\\Throws(\\LogicException::class)] #[\\PHPVerify\\Ensures('\$this->n === 0')] public function __construct(bool \$fail) { if (\$fail) { \$this->n = 5; throw new \\LogicException(); } } } final class B extends A { #[\\PHPVerify\\Ensures('\$this->n === 0')] public function __construct() { try { parent::__construct(true); } catch (\\LogicException) {} } }", 'B::__construct', $unknown];
        yield 'abstract class' => ['abstract class A {} ' . self::TRUE . ' function f(): int { $a = new A(); return 1; }', 'f', $unknown, 'A is abstract'];
        yield 'private inherited constructor' => ['class A { ' . self::TRUE . ' private function __construct() {} } final class B extends A {} ' . self::TRUE . ' function f(): int { $b = new B(); return 1; }', 'f', $unknown, 'is private or not certain'];
    }

    /** @return iterable<string, array{0: string, 1: string, 2: VerificationStatus, 3?: ?string}> Invariants and transitions. */
    public static function rules(): iterable
    {
        [$verified, $unknown] = [VerificationStatus::Verified, VerificationStatus::Unknown];
        $base = "#[\\PHPVerify\\Invariant('\$this->n >= 0')] class Base { protected int \$n = 0; #[\\PHPVerify\\Ensures('\$result === \$this->n && \$result >= 0')] public function n(): int { return \$this->n; } } final class Child extends Base { %s }";
        $set = "#[\\PHPVerify\\Modifies('\$this->n')] #[\\PHPVerify\\Ensures('true')] public function set(): void { \$this->n = %d; }";
        yield 'inherited invariant is assumed' => [sprintf($base, sprintf($set, 1)), 'Base::n', $verified];
        yield 'inherited invariant is kept' => [sprintf($base, sprintf($set, 1)), 'Child::set', $verified];
        yield 'inherited invariant is broken' => [sprintf($base, sprintf($set, -1)), 'Child::set', $unknown, 'class invariant'];
        yield 'subclass breaking the invariant costs trust in the parent' => [sprintf($base, sprintf($set, -1)), 'Base::n', $unknown, 'Child::set'];
        yield 'subclass without contracts costs trust in the parent' => [sprintf($base, 'public function spoil(): void { $this->n = -1; }'), 'Base::n', $unknown, 'method Child::spoil may write properties'];
        yield 'subclass constructor without a contract costs trust in the parent' => [sprintf($base, 'public function __construct() { $this->n = -1; }'), 'Base::n', $unknown, 'its subclass Child: its constructor has no contract'];
        yield 'invariant over inherited state the parent may change' => ["class Base { protected int \$n = 0; } #[\\PHPVerify\\Invariant('\$this->n >= 0')] final class Child extends Base { " . self::TRUE . ' public function one(): int { return 1; } }', 'Child::one', $unknown, 'Unsupported invariant'];

        $own = "class Base { #[\\PHPVerify\\Ensures('\$result === 1')] public function run(): int { return \$this->step(); } #[\\PHPVerify\\Ensures('\$result === 1')] public function step(): int { return 1; } } #[\\PHPVerify\\Invariant('\$this->k === 1')] final class Child extends Base { private int \$k = 1; #[\\PHPVerify\\Ensures('\$result === 1')] public function step(): int { return \$this->k; } #[\\PHPVerify\\Modifies('\$this->k')] #[\\PHPVerify\\Ensures('true')] public function broken(): void { \$this->k = 2; %s \$this->k = 1; } }";
        yield 'override relying on the invariant of the subclass' => [sprintf($own, ''), 'Child::step', $verified];
        yield 'inherited method reaching it' => [sprintf($own, ''), 'Base::run', $verified];
        yield 'invariant broken while an inherited method runs' => [sprintf($own, '$this->run();'), 'Child::broken', $unknown];
        yield 'invariant broken while the object is passed as its parent' => [sprintf($own, 'take($this);') . " #[\\PHPVerify\\Ensures('\$result === 1')] function take(Base \$b): int { return \$b->run(); }", 'Child::broken', $unknown];

        $grows = "#[\\PHPVerify\\Transition('\$this->n >= \\PHPVerify\\old(\$this->n)')] class Base { protected int \$n = 0; } final class Child extends Base { #[\\PHPVerify\\Modifies('\$this->n')] #[\\PHPVerify\\Ensures('true')] public function set(): void { \$this->n = %s; } }";
        yield 'inherited transition is kept' => [sprintf($grows, '$this->n > 5 ? $this->n : 5'), 'Child::set', $verified];
        yield 'inherited transition is broken' => [sprintf($grows, '0'), 'Child::set', $unknown, 'class transition'];
        yield 'method without a contract escaping an inherited transition' => ['#[\PHPVerify\Transition(\'$this->n >= \PHPVerify\old($this->n)\')] class Base { protected int $n = 0; } final class Child extends Base { public function reset(): void { $this->n = 0; } }', 'Child::reset', $unknown, 'Cannot establish class transition'];
    }

    /** @return array<string, VerificationResult> */
    private function resultsOf(string $source, ProjectEvidenceData $outside): array
    {
        $project = (new SourceVerifier(new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3')))->verifiedProject([new SourceFileData('a.php', "<?php {$source}")], $outside);
        $results = $project->files[0]->results();
        self::assertNull($results->error, (string) $results->error);

        return array_column(array_map(static fn (VerificationResult $result): array => [$result->declaration(), $result], $results->results), 1, 0);
    }
}
