<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPVerify\Contract\SelfTypeResolver;
use PHPVerify\VerificationResult;
use PHPVerify\VerificationStatus;

require_once __DIR__ . '/ProjectTestCase.php';

/**
 * `self` in the types of classes and in `new self(...)`, which denotes the class whose declaration contains it.
 */
final class SelfTypeTest extends ProjectTestCase
{
    private const string ENTRY = <<<'PHP'
        final class Entry
        {
            #[\PHPVerify\Ensures('$this->value === $value && $this->next === $next')]
            public function __construct(private int $value, private ?self $next = null) {}
            #[\PHPVerify\Ensures('$result === $this->value')]
            public function value(): int { return $this->value; }
            #[\PHPVerify\Ensures('$result === $this->next')]
            public function next(): ?self { return $this->next; }
            #[\PHPVerify\Ensures('$result->value() === $value && $result->next === $this')]
            public function push(int $value): self { return new self($value, $this); }
            #[\PHPVerify\Ensures('$result === ($this->value === $other->value)')]
            public function equals(self $other): bool { return $this->value === $other->value; }
            #[\PHPVerify\Ensures('$result === ($other === null ? 0 : $other->value)')]
            public static function valueOf(null|self $other): int { return $other === null ? 0 : $other->value; }
            #[\PHPVerify\Ensures('$result->value() === 0 && $result->next === null')]
            public static function zero(): SELF { return new Self(0); }
            #[\PHPVerify\Modifies('$this->next')]
            #[\PHPVerify\Ensures('$this->next === $next && $this->value() === \PHPVerify\old($this->value())')]
            public function link(?self $next): void { $this->next = $next; }
        }

        PHP;

    #[DataProvider('supported')]
    #[DataProvider('unsupported')]
    public function testSelf(string $source, string $name, VerificationStatus $expected, ?string $message = null): void
    {
        $result = $this->resultsOf(['a.php' => "<?php {$source}"])[$name] ?? self::fail("No result of {$name}.");

        self::assertSame($expected, $result->status, $result->message);
        if ($message !== null) {
            self::assertStringContainsString($message, $result->message);
        }
    }

    /**
     * @return iterable<string, array{string, string, VerificationStatus, 3?: string}>
     */
    public static function supported(): iterable
    {
        $verified = VerificationStatus::Verified;
        $unknown = VerificationStatus::Unknown;

        foreach (['__construct', 'next', 'push', 'equals', 'valueOf', 'zero', 'link'] as $method) {
            yield "method {$method}" => [self::ENTRY, "Entry::{$method}", $verified];
        }
        yield 'class in a namespace' => ['namespace App\Data; ' . self::ENTRY, 'App\Data\Entry::push', $verified];
        yield 'caller outside the class' => [self::ENTRY . "#[\\PHPVerify\\Ensures('\$result->value() === 3')] function run(Entry \$e): Entry { return \$e->push(2)->push(3); }", 'run', $verified];
        yield 'wrong value of a new object' => ["final class A { #[\\PHPVerify\\Ensures('\$this->n === \$n')] public function __construct(public int \$n) {} #[\\PHPVerify\\Ensures('\$result->n === 2')] public static function make(): self { return new self(1); } }", 'A::make', $unknown, 'Postconditions do not follow'];
        yield 'precondition of the constructor' => ["final class A { #[\\PHPVerify\\Requires('\$n > 0')] #[\\PHPVerify\\Ensures('\$this->n === \$n')] public function __construct(public int \$n) {} #[\\PHPVerify\\Ensures('\$result->n === \$n')] public static function make(int \$n): self { return new self(\$n); } }", 'A::make', $unknown, 'precondition'];
        yield 'constructor that is not verified' => ["final class A { #[\\PHPVerify\\Ensures('\$this->n === 5')] public function __construct(public int \$n) {} #[\\PHPVerify\\Ensures('true')] public static function make(int \$n): self { return new self(\$n); } }", 'A::make', $unknown, 'not verified'];
        yield 'null for a type that does not permit it' => ["final class A { #[\\PHPVerify\\Ensures('true')] public static function make(?A \$a): self { return \$a; } }", 'A::make', $unknown];
        yield 'same class as in the interface' => ["interface Makes { public function make(): A; } final class A implements Makes { #[\\PHPVerify\\Ensures('\$result === \$this')] public function make(): self { return \$this; } }", 'A::make', $verified];
        yield 'argument of the constructor of an anonymous class' => ["final class A { #[\\PHPVerify\\Ensures('\$result === 1')] public function n(): int { return 1; } #[\\PHPVerify\\Ensures('true')] public static function make(): object { return new class(new self()) {}; } }", 'A::n', $verified];
        yield 'enum' => ["enum Side { case Left; case Right; #[\\PHPVerify\\Ensures('\$result === (\$this === \$other)')] public function is(self \$other): bool { return \$this === \$other; } #[\\PHPVerify\\Ensures('\$result !== \$this')] public function flip(): static { return \$this === self::Left ? static::Right : self::Left; } }", 'Side::flip', $verified];
        yield 'class trust follows a writer through self' => ["final class A { private int \$n = 1; public static function spoil(self \$a): void { \$a->n = 2; } #[\\PHPVerify\\Ensures('\$result === \$this->n')] public function n(): int { return \$this->n; } }", 'A::n', $unknown];
    }

    /**
     * @return iterable<string, array{string, string, VerificationStatus, 3?: string}>
     */
    public static function unsupported(): iterable
    {
        $unknown = VerificationStatus::Unknown;
        $relative = 'relative class name';
        $method = "#[\\PHPVerify\\Ensures('true')] public function m(self \$o): int { return 1; }";

        yield 'class that is not final' => ["class A { {$method} }", 'A::m', $unknown, 'it is not final, and it is not established that no other code extends it'];
        yield 'class extending one that is not declared' => ["final class A extends B { {$method} }", 'A::m', $unknown, 'it extends B, which the analysed source does not declare exactly once'];
        yield 'class using a trait' => ["trait T {} final class A { use T; {$method} }", 'A::m', $unknown, 'traits are not supported'];
        yield 'class declared twice' => ["namespace N { final class A { {$method} } } namespace N { final class A {} }", 'N\A::m', $unknown];
        yield 'interface' => ["interface A { {$method} }", 'A::m', $unknown];
        yield 'trait' => ["trait T { {$method} }", 'T::m', $unknown];
        yield 'interface method naming the interface' => ["interface Same { #[\\PHPVerify\\Ensures('true')] public function same(self \$o): bool; } final class A implements Same { #[\\PHPVerify\\Ensures('true')] public function same(Same \$o): bool { return true; } }", 'A::same', $unknown];
        yield 'late static return type' => ["final class A { #[\\PHPVerify\\Ensures('true')] public function m(): static { return \$this; } }", 'A::m', $unknown, "{$relative} static"];
        yield 'late static construction' => ["final class A { #[\\PHPVerify\\Ensures('true')] public static function m(): self { return new static(); } }", 'A::m', $unknown, "{$relative} static"];
        yield 'parent' => ["final class A { #[\\PHPVerify\\Ensures('true')] public static function m(): self { return new parent(); } }", 'A::m', $unknown, "{$relative} parent"];
        yield 'self in a contract' => ["final class A { #[\\PHPVerify\\Ensures('\$result === self::one()')] public static function m(): int { return 1; } }", 'A::m', $unknown];
        yield 'self in PHPDoc' => ["final class A { /** @param list<self> \$l */ #[\\PHPVerify\\Ensures('true')] public static function m(array \$l): int { return \$l[0]->n ?? 1; } }", 'A::m', $unknown];
        yield 'self outside a class' => ["#[\\PHPVerify\\Ensures('true')] function m(self \$o): int { return 1; }", 'm', $unknown, "{$relative} self"];
        yield 'self outside a class after one' => ["final class A {} #[\\PHPVerify\\Ensures('true')] function m(self \$o): int { return 1; }", 'm', $unknown, "{$relative} self"];
    }

    public function testNoAnonymousClassOrNestedFunctionTakesTheNameOfTheClassAroundIt(): void
    {
        $nodes = (new NodeTraverser(new NameResolver(), new SelfTypeResolver()))->traverse(
            (new ParserFactory())->createForHostVersion()->parse('<?php final class A { public self $a; function m(self $b): ?self { function f(self $c): self { return new self(); } $x = new class(new self()) { public self $d; function n(): self|int { return new self(); } }; return new self(); } }') ?? [],
        );

        self::assertSame(
            'final class A { public \A $a; function m(\A $b): ?\A { function f(self $c): self { return new self(); } $x = new class(new \A()) { public self $d; function n(): self|int { return new self(); } }; return new \A(); } }',
            trim((string) preg_replace('/\s+/', ' ', (new Standard())->prettyPrint($nodes))),
        );
    }

    /**
     * Compares each query of the objects PHP creates with the value the contracts determine.
     */
    public function testObjectsAreThosePhpCreates(): void
    {
        $namespace = 'PHPVerify\Tests\Self' . bin2hex(random_bytes(6));
        eval("namespace {$namespace}; " . self::ENTRY);
        $class = "{$namespace}\\Entry";
        $first = new $class(7);
        $second = $first->push(8);
        $observed = [
            '$second->value()' => $second->value(),
            '$second->next === $first' => $second->next() === $first,
            '$first->next === null' => $first->next() === null,
            '$first->equals($second)' => $first->equals($second),
        ];
        self::assertSame($class, $second::class);
        self::assertSame($class, $class::zero()::class);

        $source = '<?php ' . self::ENTRY;
        $expected = [];
        foreach ($observed as $query => $value) {
            foreach (['===' => VerificationStatus::Verified, '!==' => VerificationStatus::Unknown] as $operator => $status) {
                $name = 'run' . count($expected);
                $clause = str_replace('$second', '$result', $query);
                $source .= "#[\\PHPVerify\\Requires('\$first->value() === 7 && \$first->next === null')] #[\\PHPVerify\\Ensures('({$clause}) {$operator} " . var_export($value, true) . "')] function {$name}(Entry \$first): Entry { return \$first->push(8); }\n";
                $expected[$name] = $status;
            }
        }
        $results = $this->resultsOf(['a.php' => $source]);

        self::assertSame($expected, array_map(static fn (VerificationResult $result): VerificationStatus => $result->status, array_intersect_key($results, $expected)));
    }
}
