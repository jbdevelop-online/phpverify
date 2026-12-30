<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPVerify\VerificationStatus;

require_once __DIR__ . '/ProjectTestCase.php';

/**
 * Trust in classes beside code that calls closures it is given, such as middleware.
 */
final class ClosureCallTest extends ProjectTestCase
{
    private const string PURSE = "final class Purse { #[\\PHPVerify\\Ensures('\$this->n === \$n')] public function __construct(private int \$n) {} #[\\PHPVerify\\Ensures('\$result === \$this->n')] public function n(): int { return \$this->n; } }";

    private const string ESCAPE = '<?php function hold(Purse $p): array { return [$p]; }';

    #[DataProvider('harmless')]
    public function testCallingAClosureWithOneArgumentKeepsTrust(string $code): void
    {
        $result = $this->resultsOf(['a' => '<?php ' . self::PURSE, 'b' => "<?php {$code}", 'c' => self::ESCAPE])['Purse::n'];

        self::assertSame(VerificationStatus::Verified, $result->status, $result->message);
    }

    /** @return iterable<string, array{string}> */
    public static function harmless(): iterable
    {
        yield 'middleware' => ['use Closure; final class Guard { public function handle(object $request, Closure $next): mixed { if ($request === $this) { return null; } return $next($request); } }'];
        yield 'nullable closure' => ['function f(?\Closure $next, object $o): mixed { return $next === null ? null : 1; } function g(\Closure $next, object $o): mixed { return $next($o); }'];
        yield 'scalar first argument' => ['function f(callable $read, mixed $id, array $input): mixed { return $read((int) $id, $input) ?? \call_user_func($read, (bool) $id, $input); }'];
        yield 'closures of named callables elsewhere' => ['function f(\Closure $next, object $o): mixed { return $next($o); } function g(): array { return [strlen(...), \Closure::fromCallable("trim"), \Closure::fromCallable([new \DateTime(), "format"])]; }'];
    }

    #[DataProvider('dangerous')]
    public function testOtherUnresolvedCallsLoseTrustWhereAnObjectEscapes(string $code): void
    {
        $result = $this->resultsOf(['a' => '<?php ' . self::PURSE, 'b' => "<?php {$code}", 'c' => self::ESCAPE])['Purse::n'];

        self::assertSame(VerificationStatus::Unknown, $result->status);
        self::assertStringContainsString('not assumed well-formed', $result->message);
    }

    /** @return iterable<string, array{string}> */
    public static function dangerous(): iterable
    {
        yield 'any callable' => ['function f(callable $next, object $o): mixed { return $next($o); }'];
        yield 'no type' => ['function f($next, object $o): mixed { return $next($o); }'];
        yield 'class of the same name' => ['namespace A; function f(Closure $next, object $o): mixed { return $next($o); }'];
        yield 'union' => ['function f(\Closure|array $next, object $o): mixed { return $next($o); }'];
        yield 'two arguments' => ['function f(\Closure $next, object $o, mixed $c): mixed { return $next($o, $c); }'];
        yield 'array as the first argument' => ['function f(callable $read, mixed $id, array $input): mixed { return $read((array) $id, $input); }'];
        yield 'unpacked arguments' => ['function f(\Closure $next, array $o): mixed { return $next(...$o); }'];
        yield 'named argument' => ['function f(\Closure $next, object $o): mixed { return $next(array: $o); }'];
        yield 'replaced parameter' => ['function f(\Closure $next, object $o, array $c): mixed { $next = $c; return $next($o); }'];
        yield 'reference to the parameter' => ['function f(\Closure $next, object $o, array $c): mixed { $r = &$next; $r = $c; return $next($o); }'];
        yield 'reference parameter' => ['function f(\Closure &$next, object $o): mixed { return $next($o); }'];
        yield 'parameter passed on' => ['function f(\Closure $next, object $o): mixed { change($next); return $next($o); }'];
        yield 'variable variable' => ['function f(\Closure $next, object $o, string $v, array $c): mixed { $$v = $c; return $next($o); }'];
        yield 'extracted variables' => ['function f(\Closure $next, object $o, array $v): mixed { \extract($v); return $next($o); }'];
        yield 'closure of an unnamed callable' => ['function f(\Closure $next, object $o): mixed { return $next($o); } function g(array $c): \Closure { return $c(...); }'];
        yield 'closure made of an unnamed callable' => ['function f(\Closure $next, object $o): mixed { return $next($o); } function g(object $w, object $o): mixed { return f(\Closure::fromCallable([$w, "exchange" . "Array"]), $o); }'];
        yield 'closure of a callable with reordered items' => ['function f(\Closure $next, object $o): mixed { return $next($o); } function g(string $m): \Closure { return [1 => $m, 0 => "Closure"](...); }'];
        yield 'closure of an unnamed method' => ['function f(\Closure $next, object $o): mixed { return $next($o); } function g(object $w, string $m): \Closure { return $w->$m(...); }'];
        yield 'closures made by a callback' => ['function f(\Closure $next, object $o): mixed { return $next($o); } function g(array $c): array { return \array_map("Closure::fromCallable", $c); }'];
        yield 'closure of a reflected function' => ['function f(\Closure $next, object $o): mixed { return $next($o); } function g(\ReflectionFunction $r): \Closure { return $r->getClosure(); }'];
        yield 'closure of a replacing method' => ['function f(\Closure $next, object $o): mixed { return $next($o); } function g(\ArrayObject $w): \Closure { return $w->exchangeArray(...); }'];
    }

    public function testPhpRejectsWalkingAnObjectWithOneArgument(): void
    {
        foreach (['array_walk', 'array_walk_recursive', 'mb_convert_variables'] as $function) {
            $object = new \ArrayObject();
            $closure = \Closure::fromCallable($function);
            try {
                $closure($object);
                self::fail($function);
            } catch (\ArgumentCountError) {
                self::assertGreaterThan(1, (new \ReflectionFunction($function))->getNumberOfRequiredParameters());
            }
        }
    }
}
