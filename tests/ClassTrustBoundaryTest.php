<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhp;
use PHPVerify\VerificationStatus;

require_once __DIR__ . '/ProjectTestCase.php';

/**
 * Trust in classes beside code that breaks an invariant from outside the class, which PHP itself confirms.
 */
final class ClassTrustBoundaryTest extends ProjectTestCase
{
    private const string PURSE = <<<'PHP'
        #[\PHPVerify\Invariant('$this->n >= 0')]
        final class Purse
        {
            #[\PHPVerify\Requires('$n >= 0')]
            #[\PHPVerify\Ensures('$this->n === $n')]
            public function __construct(private int $n) {}

            #[\PHPVerify\Ensures('$result >= 0')]
            public function n(): int { return $this->n; }
        }
        PHP;

    private const string SUPPORT = <<<'PHP'
        function smash(mixed &$value): void { $value = -1; }
        function spill(\ArrayAccess $w): void { $w["\0Purse\0n"] = -1; }
        function pass(\Closure $next, object $o): mixed { return $next($o); }
        PHP;

    #[DataProvider('attacks')]
    public function testCodeThatBreaksAnInvariantCostsTrust(string $code, int $version = 80300): void
    {
        if (PHP_VERSION_ID >= $version) {
            self::assertSame('-1', $this->stateAfter($code), 'PHP must show that the code breaks the invariant.');
        }
        $result = $this->resultsOf(['a' => '<?php ' . self::PURSE, 'b' => '<?php ' . self::SUPPORT . $code])['Purse::n'];

        self::assertSame(VerificationStatus::Unknown, $result->status);
        self::assertStringContainsString('not assumed well-formed', $result->message);
    }

    #[RequiresPhp('>= 8.5.0')]
    public function testPipedObjectCostsTrust(): void
    {
        $this->testCodeThatBreaksAnInvariantCostsTrust('function attack(Purse $p): void { $w = new \ArrayObject(); $p |> [$w, "exchange" . "Array"]; spill($w); }');
    }

    /** @return iterable<string, array{0: string, 1?: int}> */
    public static function attacks(): iterable
    {
        $attack = static fn (string $body, string $before = ''): string => "{$before} function attack(Purse \$p): void { {$body} }";
        $walk = '"array" . "_walk"';
        $exchange = '[$w, "exchange" . "Array"]';

        yield 'array_map' => [$attack("\\array_map({$walk}, [\$p], ['smash']);")];
        yield 'usort with named arguments' => [$attack("\$a = [\$p, 'smash']; \\usort(array: \$a, callback: {$walk});")];
        yield 'array_map with an unpacked callback' => [$attack("\\array_map(...[{$walk}, [\$p], ['smash']]);")];
        yield 'array_map with a parameter' => [$attack("go({$walk}, [\$p], ['smash']);", 'function go(callable $f, array $a, array $b): void { \array_map($f, $a, $b); }')];
        yield 'array_map with a computed method' => [$attack("\$w = new \\ArrayObject(); \\array_map({$exchange}, [\$p]); spill(\$w);")];
        yield 'array_map with a method passed on' => [$attack("\$w = new \\ArrayObject(); go({$exchange}, \$p); spill(\$w);", 'function go(callable $f, Purse $p): void { \array_map($f, [$p]); }')];
        yield 'array_map with a made closure' => [$attack("\$c = \\Closure::fromCallable({$walk}); \\array_map(\$c, [\$p], ['smash']);")];
        yield 'array_map with a first-class callable' => [$attack("\$n = {$walk}; \\array_map(\$n(...), [\$p], ['smash']);")];
        yield 'array_map of a function calling its argument' => [$attack("\\array_map('call_user_func', [{$walk}], [\$p], ['smash']);")];
        yield 'array_filter with keys' => [$attack("\\array_filter(['smash' => \$p], {$walk}, ARRAY_FILTER_USE_BOTH);")];
        yield 'array_filter with a computed mode' => [$attack("\$mode = 1; \\array_filter(['smash' => \$p], {$walk}, \$mode);")];
        yield 'usort' => [$attack("\$a = [\$p, 'smash']; \\usort(\$a, {$walk});")];
        yield 'uasort' => [$attack("\$a = [\$p, 'smash']; \\uasort(\$a, {$walk});")];
        yield 'array_reduce' => [$attack("\\array_reduce(['smash'], {$walk}, \$p);")];
        yield 'array_udiff' => [$attack("\\array_udiff([\$p], ['smash'], {$walk});")];
        yield 'array_uintersect_uassoc' => [$attack("\\array_uintersect_uassoc(['k' => \$p], ['k' => 'smash'], {$walk}, 'strcmp');")];
        yield 'array_find' => [$attack("\\array_find(['smash' => \$p], {$walk});"), 80400];
        yield 'array_any' => [$attack("\\array_any(['smash' => \$p], {$walk});"), 80400];
        yield 'iterator_apply' => [$attack("\\iterator_apply(new \\ArrayIterator([1]), {$walk}, [\$p, 'smash']);")];
        yield 'CallbackFilterIterator' => [$attack("foreach (new \\CallbackFilterIterator((static function () use (\$p) { yield 'smash' => \$p; })(), {$walk}) as \$_) {}")];
        yield 'subclass of CallbackFilterIterator' => [$attack("foreach (new Filter((static function () use (\$p) { yield 'smash' => \$p; })(), {$walk}) as \$_) {}", 'final class Filter extends \CallbackFilterIterator {}')];
        yield 'Fiber' => [$attack("(new \\Fiber({$walk}))->start(\$p, 'smash');")];
        yield 'sorting an ArrayObject' => [$attack("(new \\ArrayObject([\$p, 'smash']))->uasort({$walk});")];
        yield 'sorting an ArrayObject by an array callable' => [$attack("\\call_user_func([new \\ArrayObject([\$p, 'smash']), 'uasort'], {$walk});")];
        yield 'closure of a sorting method' => [$attack("pass((new \\ArrayObject([[\$w = new \\ArrayObject(), 'exchange' . 'Array'], \$p]))->uasort(...), new class { public function __invoke(array \$f, Purse \$p): int { \$f(\$p); return 0; } }); spill(\$w);")];
        yield 'call_user_func_array called by call_user_func' => [$attack("\\call_user_func('call_user_func_array', {$walk}, [\$p, 'smash']);")];
        yield 'computed function named by a string cast' => [$attack("read('call_user_func' . '_array', 'call_user' . '_func', [{$walk}, \$p, 'smash']);", 'function read(callable $read, mixed $id, array $input): mixed { return $read((string) $id, $input); }')];
        yield 'computed function given an interpolated name' => [$attack("read('call_user_func' . '_array', 'call_user' . '_func', [{$walk}, \$p, 'smash']);", 'function read(callable $read, mixed $id, array $input): mixed { return $read("{$id}", $input); }')];
        yield 'computed function given the name of one calling its argument' => [$attack("\$f = 'call_user_func' . '_array'; \$a = [{$walk}, \$p, 'smash']; \$f('call_user_func', \$a);")];
        yield 'closures made by a computed callback' => [$attack("\$w = new \\ArrayObject(); foreach (\\array_map('Closure::from' . 'Callable', [{$exchange}]) as \$c) { pass(\$c, \$p); } spill(\$w);")];
        yield 'alias of a computed class' => [$attack('spill(new Bag($p));', '\class_alias("Array" . "Object", "Bag");')];
        yield 'alias of a class calling callbacks' => [$attack("foreach (new Filter((static function () use (\$p) { yield 'smash' => \$p; })(), {$walk}) as \$_) {}", '\class_alias("CallbackFilterIterator", "Filter");')];
        yield 'alias of Closure' => [$attack("\$w = new \\ArrayObject(); pass(Maker::fromCallable({$exchange}), \$p); spill(\$w);", '\class_alias(\Closure::class, "Maker");')];

        yield 'closure called on the object' => [$attack('(function () { $this->n = -1; })->call($p);')];
        yield 'closure bound by bind' => [$attack('\Closure::bind(function () use ($p) { $p->n = -1; }, null, Purse::class)();')];
        yield 'closure bound by bindTo' => [$attack('(function () { $this->n = -1; })->bindTo($p, Purse::class)();')];
        yield 'arrow function bound by bindTo' => [$attack('(fn () => $this->n = -1)->bindTo($p, Purse::class)();')];
        yield 'closure returning a reference' => [$attack('$r = &\Closure::bind(function &() { return $this->n; }, $p, Purse::class)(); $r = -1;')];
        yield 'closure of a stored function' => [$attack('$f = function () { $this->n = -1; }; $f->call($p);')];
        yield 'rebinding by an array callable' => [$attack('\call_user_func([function () { $this->n = -1; }, "call"], $p);')];
        yield 'rebinding by a string' => [$attack('\call_user_func("Closure::bind", function () use ($p) { $p->n = -1; }, null, Purse::class)();')];
        yield 'rebinding by a computed method' => [$attack('$m = "bi" . "nd"; \Closure::$m(function () use ($p) { $p->n = -1; }, null, Purse::class)();')];
        yield 'rebinding by a computed class' => [$attack('$c = "Clo" . "sure"; $c::bind(function () use ($p) { $p->n = -1; }, null, Purse::class)();')];
        yield 'closure of the rebinding method' => [$attack('pass((function () { $this->n = -1; })->call(...), $p);')];

        yield 'reflection' => [$attack('(new \ReflectionProperty($p, "n"))->setValue($p, -1);')];
        yield 'reflection with named arguments' => [$attack('(new \ReflectionProperty($p, "n"))->setValue(value: -1, objectOrValue: $p);')];
        yield 'reflection passed on' => [$attack('foreach ((new \ReflectionObject($p))->getProperties() as $r) { write($r, $p); }', 'function write($r, object $o): void { $r->setValue($o, -1); }')];
        yield 'reflection by an array callable' => [$attack('\call_user_func([new \ReflectionProperty($p, "n"), "setValue"], $p, -1);')];
        yield 'reflection of a computed class' => [$attack('$c = "Reflec" . "tionProperty"; (new $c("Purse", "n"))->setValue($p, -1);')];
        yield 'alias of a reflection class' => [$attack('(new Property("Purse", "n"))->setValue($p, -1);', '\class_alias("ReflectionProperty", "Property");')];
        yield 'reflection without a constructor' => [$attack('$r = new \ReflectionClass("Purse"); $f = [$r, "newInstance" . "WithoutConstructor"]; $GLOBALS["p"] = $f(); (new \ReflectionProperty("Purse", "n"))->{"set" . "Value"}($GLOBALS["p"], -1);')];
        yield 'reflection of a function' => [$attack("(new \\ReflectionFunction({$walk}))->invoke(\$p, 'smash');")];
        yield 'reflection of a function with an array' => [$attack("(new \\ReflectionFunction({$walk}))->invokeArgs([\$p, 'smash']);")];
        yield 'reflection creating a wrapper' => [$attack('spill((new \ReflectionClass("Array" . "Object"))->newInstance($p));')];
        yield 'reflection creating a wrapper with an array' => [$attack('spill((new \ReflectionClass("Array" . "Object"))->newInstanceArgs([$p]));')];
        yield 'raw value' => [$attack('(new \ReflectionProperty($p, "n"))->setRawValue($p, -1);'), 80400];
        yield 'lazy object' => [$attack('$GLOBALS["p"] = (new \ReflectionClass("Purse"))->newLazyGhost(function (Purse $g): void { (new \ReflectionProperty("Purse", "n"))->setRawValue($g, -1); });'), 80400];

        $data = "'O:5:\"Purse\":1:{s:8:\"' . \"\\0\" . 'Purse' . \"\\0\" . 'n\";i:-1;}'";
        $literal = '"O:5:\"Purse\":1:{s:8:\"\0Purse\0n\";i:-1;}"';
        yield 'unserialize' => [$attack("\$GLOBALS['p'] = \\unserialize({$data});")];
        yield 'unserialize permitting the class' => [$attack("\$GLOBALS['p'] = \\unserialize({$data}, ['allowed_classes' => [Purse::class]]);")];
        yield 'unserialize permitting an alias' => [$attack("\$GLOBALS['p'] = \\unserialize({$data}, ['allowed_classes' => ['Wallet', 'purse']]);", '\class_alias("Purse", "Wallet");')];
        yield 'unserialize with a misspelled option' => [$attack("\$GLOBALS['p'] = \\unserialize({$data}, ['Allowed_classes' => false]);")];
        yield 'unserialize as a callback' => [$attack("\$GLOBALS['p'] = \\array_map('unserialize', [{$data}])[0];")];
        yield 'unserialize as a closure' => [$attack("\$GLOBALS['p'] = restore(\\unserialize(...), {$data});", 'function restore(\Closure $c, string $s): mixed { return $c($s); }')];
        yield 'computed function given a serialized object' => [$attack("\$f = 'unser' . 'ialize'; \$GLOBALS['p'] = \$f({$literal});")];
        yield 'unserialization of an ArrayObject' => [$attack("\$a = new \\ArrayObject(); \$a->unserialize('x:i:0;a:1:{i:0;' . {$data} . '};m:a:0:{}'); \$GLOBALS['p'] = \$a[0];")];
        yield 'session data' => [$attack("\\session_start(); \\session_decode('k|' . {$data}); \$GLOBALS['p'] = \$_SESSION['k'];")];

        $fetch = static fn (string $body): string => $attack("\$s = (new \\PDO('sqlite::memory:'))->query('select -1 as n'); {$body}");
        yield 'rows fetched into a class' => [$fetch('$s->setFetchMode(\PDO::FETCH_CLASS | \PDO::FETCH_PROPS_LATE, "Purse", [5]); $GLOBALS["p"] = $s->fetch();')];
        yield 'rows fetched by a mode in a variable' => [$fetch('$m = 8 | \PDO::FETCH_PROPS_LATE; $s->setFetchMode($m, "Purse", [5]); $GLOBALS["p"] = $s->fetch();')];
        yield 'rows fetched by a mode named in a string' => [$fetch('$m = \constant("PDO::FETCH_CLASS"); $GLOBALS["p"] = $s->fetchAll($m | \PDO::FETCH_PROPS_LATE, "Purse", [5])[0];')];
        yield 'rows passed to a computed function' => [$attack("\$f = 'unser' . 'ialize'; \$q = \"select 'O:5:\\\"Purse\\\":1:{s:8:\\\"' || char(0) || 'Purse' || char(0) || 'n\\\";i:-1;}'\"; \$GLOBALS['p'] = (new \\PDO('sqlite::memory:'))->query(\$q)->fetchAll(\\PDO::FETCH_FUNC, \$f)[0];")];

        yield 'eval' => [$attack('eval(\'\array_\' . \'walk($p, "smash");\');')];
        yield 'clone with properties in a bound closure' => [$attack('$GLOBALS["p"] = (function () { return clone($this, ["n" => -1]); })->call($p);'), 80500];
        yield 'clone as a callback in a bound closure' => [$attack('$GLOBALS["p"] = (function () { return \array_map("clone", [$this], [["n" => -1]])[0]; })->call($p);'), 80500];
        yield 'clone as a closure in a bound closure' => [$attack('$GLOBALS["p"] = (function () { $c = clone(...); return $c($this, ["n" => -1]); })->call($p);'), 80500];
    }

    #[DataProvider('hydrations')]
    public function testDatabaseRowsFetchedIntoAClassCostTrust(string $code): void
    {
        $class = '#[\PHPVerify\Invariant("\$this->n >= 0")] final class Row { private int $n = 0; #[\PHPVerify\Ensures("\$this->n === 0")] public function __construct() {} #[\PHPVerify\Ensures("\$result >= 0")] public function n(): int { return $this->n; } }';
        $code = "function load(\\PDOStatement \$s): Row { {$code} }";

        self::assertSame('-1', $this->outputOf("{$class} {$code} echo load((new \\PDO('sqlite::memory:'))->query('select -1 as n'))->n();"));
        self::assertSame(VerificationStatus::Unknown, $this->resultsOf(['a' => "<?php {$class}", 'b' => "<?php {$code}"])['Row::n']->status);
    }

    /** @return iterable<string, array{string}> */
    public static function hydrations(): iterable
    {
        yield 'fetchObject' => ['return $s->fetchObject(Row::class);'];
        yield 'fetchObject by a computed method' => ['$m = "fetch" . "Object"; return $s->$m("Row");'];
        yield 'fetchObject by an array callable' => ['return \call_user_func([$s, "fetchObject"], "Row");'];
        yield 'fetchAll' => ['return $s->fetchAll(\PDO::FETCH_CLASS, "Row")[0];'];
        yield 'fetch mode as a number' => ['$s->setFetchMode(8, "Row"); return $s->fetch();'];
    }

    #[DataProvider('copies')]
    public function testCopyWithOtherValuesCostsTrust(string $property, string $method): void
    {
        $source = "<?php #[\\PHPVerify\\Invariant('\$this->n >= 0')] final class Cell { #[\\PHPVerify\\Requires('\$n >= 0')] #[\\PHPVerify\\Ensures('\$this->n === \$n')] public function __construct({$property} int \$n) {} {$method} #[\\PHPVerify\\Ensures('\$result >= 0')] public function n(): int { return \$this->n; } }";

        self::assertSame(VerificationStatus::Unknown, $this->resultsOf(['a' => $source])['Cell::n']->status);
    }

    /** @return iterable<string, array{string, string}> */
    public static function copies(): iterable
    {
        yield 'clone with properties in the class' => ['private', 'public function with(int $n): self { return clone($this, ["n" => $n]); }'];
        yield 'clone with computed properties in the class' => ['private', 'public function with(array $values): self { return clone(...[$this, $values]); }'];
        if (PHP_VERSION_ID >= 80400) {
            yield 'readonly property any code may set in a clone' => ['public public(set) readonly', ''];
        }
    }

    #[DataProvider('harmless')]
    public function testCodeThatCannotReachOtherObjectsKeepsTrust(string $code): void
    {
        $result = $this->resultsOf(['a' => '<?php ' . self::PURSE, 'b' => '<?php ' . $code])['Purse::n'];

        self::assertSame(VerificationStatus::Verified, $result->status, $result->message);
    }

    /** @return iterable<string, array{string}> */
    public static function harmless(): iterable
    {
        yield 'callbacks written in place' => ['function f(array $a): array { \usort($a, fn ($x, $y) => $x <=> $y); return \array_map(static fn ($x) => $x, \array_filter($a, function ($x) { return $x !== null; })); }'];
        yield 'callbacks named by strings' => ['function f(array $a): array { \usort($a, "strcmp"); return \array_map("trim", \array_filter($a, "strlen")); }'];
        yield 'callbacks naming methods' => ['final class C { public function f(array $a): array { \usort($a, [$this, "compare"]); return \array_map($this->g(...), \array_map([self::class, "h"], $a)); } }'];
        yield 'callbacks as first-class callables' => ['function f(array $a): array { return \array_map(\strlen(...), \array_map(C::g(...), $a)); }'];
        yield 'function without its callback' => ['function f(array $a): array { return \array_map(null, $a, ...\array_filter($a)); }'];
        yield 'array_filter as a callback' => ['function f(array $a): array { return \array_map("array_filter", $a); }'];
        yield 'filter by key' => ['function f(array $a, callable $c): array { \uksort($a, $c); return \array_filter($a, $c, \ARRAY_FILTER_USE_KEY); }'];
        yield 'closure in a variable' => ['function f(array $a): array { $compare = static fn (mixed $x, mixed $y): int => $x <=> $y; \usort($a, $compare); return \array_map($compare, $a, $a); }'];
        yield 'callable chosen among named ones' => ['function f(array $a, bool $b): array { $c = "trim"; if ($b) { $c = \strtoupper(...); } return \array_map($c, $a); }'];
        yield 'closure parameter passed one value' => ['final class C { public function __construct(private array $a) {} public function map(\Closure $f): array { return \array_map($f, $this->a); } }'];
        yield 'closure parameter called by call_user_func' => ['function f(\Closure $f, object $o): array { return [\call_user_func($f, $o), \call_user_func_array($f, [$o])]; }'];
        yield 'closure parameter called by an arrow function' => ['function f(\Closure $f): \Closure { return fn (object $o) => $f($o); }'];
        yield 'callback passed literals only' => ['function f(callable $f): array { \call_user_func_array($f, [1, "x"]); return \array_map($f, [1, 2], ["a", "b"]); }'];
        yield 'invokable object' => ['function f(array $a): array { return \array_map(new Trimmer(), $a); }'];
        yield 'functions of a namespace' => ['namespace App; function usort(array $a, callable $c): void {} function array_walk(object $o): void {} function f(array $a, callable $c, object $o): void { \App\usort($a, $c); \App\array_walk($o); }'];
        yield 'alias of a named class' => ['\class_alias("App\Old", "New_"); \class_alias(Purse::class, "Wallet");'];
        yield 'bound closure that writes no property' => ['function f(object $o): \Closure { return (function () { return $this->n; })->bindTo($o, $o::class); }'];
        yield 'clone' => ['function f(object $o): object { return clone $o; }'];
        yield 'clone with properties outside the class' => ['function f(object $o): object { return clone($o, ["n" => 1]); }'];
        yield 'reflection that only reads' => ['function f(object $o): array { $r = new \ReflectionObject($o); return [$r->getAttributes()[0]->newInstance(), $r->getProperty("n")->getValue($o)]; }'];
        yield 'methods named as those of reflection' => ['function f(object $sheet, object $command, object $o): void { $sheet->setValue($o, 1); $command->invoke($o); }'];
        yield 'unserialize without classes' => ['function f(string $s): array { return [\unserialize($s, ["allowed_classes" => false]), \unserialize($s, ["max_depth" => 5, "allowed_classes" => [\DateTimeImmutable::class]])]; }'];
        yield 'rows fetched as arrays and other objects' => ['function f(\PDO $d, string $q): array { $s = $d->query($q); $s->setFetchMode(\PDO::FETCH_ASSOC); return [$s->fetchObject(), $s->fetchObject(\stdClass::class), $s->fetchAll(\PDO::FETCH_COLUMN, 0), $s->fetchAll(\PDO::FETCH_CLASS, "stdClass"), $s->fetchAll(\PDO::FETCH_FUNC, fn ($x) => $x)]; }'];
        yield 'methods named as those of PDO' => ['function f(object $db, string $sql, array $values): array { return [$db->fetchAll($sql, $values), $db->query($sql, $values, $values)]; }'];
        yield 'method named call' => ['final class C { public int $n = 0; public function f(object $kernel): void { $kernel->call("migrate", ["--force" => true]); $this->call($kernel); $g = function () { $this->n = 1; }; $g(); } private function call(object $o): void {} }'];
    }

    #[DataProvider('unresolved')]
    public function testUnresolvedCallbacksCostTrust(string $code): void
    {
        $result = $this->resultsOf(['a' => '<?php ' . self::PURSE, 'b' => '<?php ' . $code])['Purse::n'];

        self::assertSame(VerificationStatus::Unknown, $result->status);
        self::assertStringContainsString('b:1', $result->message);
    }

    /** @return iterable<string, array{string}> */
    public static function unresolved(): iterable
    {
        yield 'variable assigned an unresolved callable' => ['function f(array $a, callable $c): void { $d = fn ($x, $y) => 0; $d = $c; \usort($a, $d); }'];
        yield 'variable captured by a closure' => ['function f(array $a, callable $c): void { $d = fn ($x, $y) => 0; (function () use (&$d, $c) { $d = $c; })(); \usort($a, $d); }'];
        yield 'variable shared with other code' => ['function f(array $a): void { global $d; $d = fn ($x, $y) => 0; \usort($a, $d); }'];
        yield 'variable of the top level' => ['$d = fn ($x, $y) => 0; \usort($argv, $d);'];
        yield 'variable passed on' => ['function f(array $a): void { $d = fn ($x, $y) => 0; replace($d); \usort($a, $d); }'];
        yield 'closure parameter passed two values' => ['function f(\Closure $f, array $a): array { return \array_map($f, $a, $a); }'];
        yield 'closure parameter comparing' => ['function f(\Closure $f, array $a): void { \usort($a, $f); }'];
        yield 'callable in a property' => ['final class C { public function __construct(private \Closure $f) {} public function g(array $a): array { return \array_map($this->f, $a); } }'];
        yield 'callable in a constant' => ['final class C { private const F = "array" . "_walk"; public function g(array $a): array { return \array_map(self::F, $a, $a); } }'];
    }

    #[DataProvider('reconstructions')]
    public function testMethodMayRunAConstructorAgainThroughACallback(string $body): void
    {
        $class = "#[\\PHPVerify\\Transition('\$this->n >= \\PHPVerify\\old(\$this->n)')] final class Counter { #[\\PHPVerify\\Ensures('\$this->n === \$n')] public function __construct(private int \$n) {} public static function run(Counter \$c): void { {$body} } }";

        self::assertSame(VerificationStatus::Unknown, $this->resultsOf(['a' => "<?php {$class}"])['Counter::run']->status);
    }

    /** @return iterable<string, array{string}> */
    public static function reconstructions(): iterable
    {
        yield 'call_user_func' => ['\call_user_func([$c, "__con" . "struct"], 0);'];
        yield 'array_map' => ['\array_map([$c, "__con" . "struct"], [0]);'];
        yield 'reflection' => ['(new \ReflectionClass($c))->getConstructor()->invoke($c, 0);'];
        yield 'reflection of a property' => ['(new \ReflectionProperty($c, "n"))->setValue($c, 0);'];
    }

    private function stateAfter(string $code): string
    {
        return $this->outputOf(self::PURSE . self::SUPPORT . "{$code}\n\$p = new Purse(5);\ntry { attack(\$p); } catch (\\Throwable) {}\necho \$p->n();");
    }

    private function outputOf(string $code): string
    {
        $script = tempnam(sys_get_temp_dir(), 'phpverify');
        file_put_contents($script, "<?php error_reporting(0); {$code}");
        try {
            return (string) shell_exec(PHP_BINARY . ' ' . escapeshellarg($script));
        } finally {
            unlink($script);
        }
    }
}
