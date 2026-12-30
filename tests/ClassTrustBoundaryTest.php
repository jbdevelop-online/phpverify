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

    /** Code through which an object of the class may be in a value whose type does not tell so. */
    private const string ESCAPE = "<?php\nfunction hold(Purse \$p): array { return [\$p]; }";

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

    #[RequiresPhp('>= 8.5.0')]
    public function testPipedCallStackCostsTrust(): void
    {
        $this->testObjectsThatEscapeTheirTypeCanBeReached('function stack(Purse $p): void { \debug_backtrace() |> reach(...); } function attack(Purse $p): void { stack($p); }');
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

        $late = '8 | \PDO::FETCH_PROPS_LATE';
        $rows = '(new \PDO("sqlite::memory:"))->query("select -1 as n")';
        yield 'rows fetched by a method given the mode' => [$attack("\$GLOBALS['p'] = (new Db())->fetchAll({$rows}, {$late}, 'Purse')[0];", 'final class Db { public function fetchAll(\PDOStatement $s, int $m, string $c): array { return $s->fetchAll($m, $c, [5]); } }')];
        yield 'rows fetched by an inherited method' => [$attack('$GLOBALS["p"] = (new Db("sqlite::memory:"))->one();', "final class Db extends \\PDO { public function one(): mixed { return \$this->query('select -1 as n', {$late}, 'Purse', [5])->fetch(); } }")];
        yield 'rows fetched by the method of the parent' => [$attack('$GLOBALS["p"] = (new Db("sqlite::memory:"))->query("select -1 as n")->fetch();', "final class Db extends \\PDO { public function query(string \$q, ?int \$m = null, mixed ...\$a): \\PDOStatement|false { return parent::query(\$q, {$late}, 'Purse', [5]); } }")];
        yield 'rows fetched by an object replacing a parameter' => [$attack("\$GLOBALS['p'] = go(new Db(), {$rows});", "final class Db { public function fetchAll(int \$m, string \$c, array \$a): array { return []; } } function go(Db \$d, \\PDOStatement \$s): mixed { \$d = \$s; return \$d->fetchAll({$late}, 'Purse', [5])[0]; }")];
        yield 'rows fetched by an implementation of an interface' => [$attack("\$GLOBALS['p'] = go({$rows});", "function go(\\Traversable \$s): mixed { return \$s->fetchAll({$late}, 'Purse', [5])[0]; }")];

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

    public function testMethodThatATraitOnlyRequiresIsThatOfPhp(): void
    {
        $source = '<?php #[\PHPVerify\Invariant("\$this->n >= 0")] final class Row { private int $n = 0; #[\PHPVerify\Ensures("\$this->n === 0")] public function __construct() {} #[\PHPVerify\Ensures("\$result >= 0")] public function n(): int { return $this->n; } } trait Fetches { %s public function fetchObject(?string $class = "stdClass", array $constructorArgs = []): object|false%s } class Rows extends \PDOStatement { use Fetches; } function load(Rows $s): object { return $s->fetchObject(Row::class); }';

        self::assertSame(VerificationStatus::Unknown, $this->resultsOf(['a' => sprintf($source, 'abstract', ';')])['Row::n']->status);
        self::assertSame(VerificationStatus::Verified, $this->resultsOf(['a' => sprintf($source, '', ' { return new Row(); }')])['Row::n']->status);
    }

    /** @return iterable<string, array{string}> */
    public static function hydrations(): iterable
    {
        yield 'fetchObject' => ['return $s->fetchObject(Row::class);'];
        yield 'fetchObject by a computed method' => ['$m = "fetch" . "Object"; return $s->$m("Row");'];
        yield 'fetchObject by an array callable' => ['return \call_user_func([$s, "fetchObject"], "Row");'];
        yield 'fetchObject with named arguments' => ['return $s->fetchObject(constructorArgs: [], class: Row::class);'];
        yield 'fetchAll with a named and an unpacked argument' => ['return $s->fetchAll(...[\PDO::FETCH_CLASS, "Row"])[0];'];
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
        $result = $this->resultsOf(['a' => '<?php ' . self::PURSE, 'b' => '<?php ' . $code, 'c' => self::ESCAPE])['Purse::n'];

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
        $open = 'final class Db { public function open(): \PDO { return new \PDO("sqlite::memory:"); } public function query(string $sql, mixed $values = null, mixed $more = null): array { return [$sql, $values, $more]; } } ';
        yield 'own method named as one of PDO' => [$open . 'final class Repo { public function f(int $id, string $t): array { return $this->query(companyId: $id, employeeType: (int) $t); } private function query(int $companyId, int $employeeType): array { return [$companyId, $employeeType]; } }'];
        yield 'methods of declared classes named as those of PDO' => [$open . 'final class Repo { public function __construct(private Db $db) {} public function f(Db $other, array $v): array { return [$this->db->query("a", $v, $v), $other->query("a", $v, $v), (new Db())->query("a", $v, $v)]; } }'];
        yield 'inherited method and method of a trait named as those of PDO' => [$open . 'trait Rows { private function fetchAll(mixed ...$a): array { return $a; } } abstract class Base { protected function query(mixed ...$a): array { return $a; } } final class Repo extends Base { use Rows; public function f(array $v): array { return [$this->query(...$v), $this->fetchAll(...$v)]; } }'];
        yield 'named arguments PDO does not have' => [$open . 'function f(object $repo, int $id, string $t): array { return $repo->query(companyId: $id, employeeType: (int) $t); }'];
        yield 'method named call' => ['final class C { public int $n = 0; public function f(object $kernel): void { $kernel->call("migrate", ["--force" => true]); $this->call($kernel); $g = function () { $this->n = 1; }; $g(); } private function call(object $o): void {} }'];
    }

    #[DataProvider('unresolved')]
    public function testUnresolvedCallbacksCostTrustWhereAnObjectEscapes(string $code): void
    {
        $result = $this->resultsOf(['a' => '<?php ' . self::PURSE, 'b' => '<?php ' . $code, 'c' => self::ESCAPE])['Purse::n'];

        self::assertSame(VerificationStatus::Unknown, $result->status);
        self::assertStringContainsString('b:1, since an object', $result->message);
        self::assertStringContainsString('at c:2.', $result->message);
        self::assertSame(VerificationStatus::Verified, $this->resultsOf(['a' => '<?php ' . self::PURSE, 'b' => '<?php ' . $code])['Purse::n']->status);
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
    }

    #[DataProvider('unnamed')]
    public function testCallableOfUnknownNameWhoseResultIsKeptCostsTrustWithoutAnEscape(string $code): void
    {
        $result = $this->resultsOf(['a' => '<?php ' . self::PURSE, 'b' => '<?php function tamper(callable $c, $o): void { $c($o, 1); }', 'c' => "<?php {$code}"])['Purse::n'];

        self::assertSame(VerificationStatus::Unknown, $result->status);
        self::assertStringContainsString('the result of a callable the source does not name, which is not only counted or read as text, at c:1', $result->message);
    }

    /** @return iterable<string, array{string}> */
    public static function unnamed(): iterable
    {
        yield 'constant' => ['final class C { private const F = "array" . "_walk"; public function g(array $a): array { return \array_map(self::F, $a, $a); } }'];
        yield 'variable of the top level' => ['function set(): void { global $f; $f = \strrev("ecartkcab_gubed"); } $f = "strlen"; set(); $x = [$f()];'];
    }

    #[DataProvider('escapes')]
    public function testObjectsThatEscapeTheirTypeCanBeReached(string $code, int $version = 80300): void
    {
        $reach = 'function reach(mixed $o): void { if (\is_iterable($o)) { foreach ($o as $k => $x) { $k instanceof Purse ? reach($k) : reach($x); } } $f = "array" . "_walk"; if ($o instanceof Purse) { $f($o, "smash"); } } ';
        $this->testCodeThatBreaksAnInvariantCostsTrust($reach . $code, $version);
    }

    /** @return iterable<string, array{0: string, 1?: int}> */
    public static function escapes(): iterable
    {
        $attack = static fn (string $body, string $before = ''): string => "{$before} function attack(Purse \$p): void { {$body} }";
        $holder = 'final class Holder { public function __construct(private Purse $held) {} public function all(): array { return \get_object_vars($this); } public function cast(): array { return (array) $this; } public function each(): void { foreach ($this as $x) { reach($x); } } }';

        yield 'untyped parameter' => [$attack('reach($p);')];
        yield 'array' => [$attack('$a = ["x" => $p]; reach($a);')];
        yield 'element of an array' => [$attack('$a = []; $a[] = $p; reach($a);')];
        yield 'chosen value' => [$attack('$x = $p ?? null; $y = \rand() < 0 ? null : $x; reach(match (true) { default => $y });')];
        yield 'assignment as a value' => [$attack('reach($x = $p);')];
        yield 'untyped property' => [$attack('$b = new Box(); $b->x = $p; reach($b->x);', 'final class Box { public $x; }')];
        yield 'dynamic property' => [$attack('$b = new \stdClass(); $b->x = $p; reach($b->x);')];
        yield 'property typed object' => [$attack('$b = new Box($p); reach($b->x);', 'final class Box { public function __construct(public object $x) {} }')];
        yield 'static property' => [$attack('Box::$x = $p; reach(Box::$x);', 'final class Box { public static mixed $x; }')];
        yield 'wider result' => [$attack('reach(same($p));', 'function same(Purse $p): object { return $p; }')];
        yield 'result of a method without a type' => [$attack('reach((new Box())->same($p));', 'final class Box { public function same(Purse $p) { return $p; } }')];
        yield 'result of a closure' => [$attack('$f = function () use ($p): Purse { return $p; }; reach($f());')];
        yield 'result of an arrow function' => [$attack('$f = fn (): Purse => $p; reach($f());')];
        yield 'generator' => [$attack('reach((function () use ($p) { yield $p; })());')];
        yield 'variadic parameter' => [$attack('all($p);', 'function all(Purse ...$ps): void { reach($ps); }')];
        yield 'reference parameter' => [$attack('$x = null; put($x, $p); reach($x);', 'function put(mixed &$x, Purse $p): void { $x = $p; }')];
        yield 'reference to an element' => [$attack('$a = [null]; $x = &$a[0]; $x = $p; reach($a);')];
        yield 'reference in an array' => [$attack('$x = null; $a = [&$x]; $x = $p; reach($a);')];
        yield 'reference of a loop' => [$attack('$a = [null]; foreach ($a as &$x) { $x = $p; } reach($a);')];
        yield 'reference captured by a closure' => [$attack('$x = null; $f = function () use (&$x) { reach($x); }; $x = $p; $f();')];
        yield 'global variable' => [$attack('global $g; $g = $p; use_it();', 'function use_it(): void { reach($GLOBALS["g"]); }')];
        yield 'compact' => [$attack('reach(\compact("p"));')];
        yield 'compact of listed names' => [$attack('reach(\compact("n", ["m", ["p"]]));')];
        yield 'compact of a name given by name' => [$attack('reach(\compact(var_name: "p"));')];
        yield 'compact of a computed name' => [$attack('$n = "p"; reach(\compact("n", $n));')];
        yield 'compact of a computed name in a list' => [$attack('$n = "p"; reach(\compact(["n", $n]));')];
        yield 'compact of unpacked names' => [$attack('$n = ["p"]; reach(\compact(...$n));')];
        yield 'compact of names unpacked in a list' => [$attack('$n = ["p"]; reach(\compact(["n", ...$n]));')];
        yield 'compact of variadic objects' => [$attack('all($p);', 'function all(Purse ...$ps): void { reach(\compact("ps")); }')];
        yield 'compact of the object itself' => ['final class Holder { public function __construct(private Purse $held) {} public function all(): array { return \compact("this"); } } function attack(Purse $p): void { foreach ((array) (new Holder($p))->all()["this"] as $x) { reach($x); } }'];
        yield 'all variables' => [$attack('reach(\get_defined_vars());')];
        yield 'all arguments' => [$attack('reach(\func_get_args());')];
        yield 'variable variable' => [$attack('$n = "p"; reach($$n);')];
        yield 'included code' => [$attack('$f = \tempnam("/tmp", "x"); \file_put_contents($f, "<?php reach(\$p);"); include $f; \unlink($f);')];
        yield 'arguments of an exception' => [$attack('try { fail($p); } catch (\LogicException $e) { reach($e->getTrace()[0]["args"]); }', 'function fail(Purse $p): never { throw new \LogicException(); }')];
        yield 'call stack' => [$attack('stack($p);', 'function stack(Purse $p): void { reach(\debug_backtrace()[0]["args"]); }')];
        $stack = 'function stack(Purse $p): void { %s }';
        yield 'call stack in a variable' => [$attack('stack($p);', sprintf($stack, '$t = \debug_backtrace(); foreach ($t as $f) { reach($f["args"]); }'))];
        yield 'call of a stack passed on' => [$attack('stack($p);', sprintf($stack, '$t = \array_slice(\debug_backtrace(), 0, 1); $f = $t[0] ?? []; reach($f);'))];
        yield 'call stack read by a computed key' => [$attack('stack($p);', sprintf($stack, '$k = "args"; reach(\debug_backtrace()[0][$k]);'))];
        yield 'column of a call stack' => [$attack('stack($p);', sprintf($stack, 'reach(\array_column(\debug_backtrace(), "args"));'))];
        yield 'call stack captured by a closure' => [$attack('stack($p);', sprintf($stack, '$t = \debug_backtrace(); (function () use ($t) { reach($t[0]["args"]); })();'))];
        yield 'call stack read by name' => [$attack('stack($p);', sprintf($stack, '$t = \debug_backtrace(); reach(\compact("t"));'))];
        yield 'call stack added to an array' => [$attack('stack($p);', sprintf($stack, '$t = [] + \debug_backtrace(); reach($t);'))];
        yield 'call stack in a property' => [$attack('stack($p);', 'final class Box { public static $x; } ' . sprintf($stack, 'Box::$x = \debug_backtrace(); reach(Box::$x);'))];
        yield 'call stack returned' => [$attack('reach(stack($p));', 'function stack(Purse $p): array { $t = \debug_backtrace(); return $t; }')];
        yield 'closure of the call stack' => [$attack('stack($p);', sprintf($stack, '$f = \debug_backtrace(...); reach($f());'))];
        yield 'properties of a holder' => [$attack('reach((new Holder($p))->all());', $holder)];
        yield 'holder as an array' => [$attack('reach((new Holder($p))->cast());', $holder)];
        yield 'loop over a holder' => [$attack('(new Holder($p))->each();', $holder)];
        yield 'property read by reflection' => [$attack('reach((new \ReflectionProperty("Holder", "held"))->getValue(new Holder($p)));', $holder)];
        yield 'variables of a closure' => [$attack('$f = function () use ($p) { return 1; }; reach((new \ReflectionFunction($f))->getStaticVariables());')];
        yield 'array access' => [$attack('reach((new Box($p))["x"]);', 'final class Box implements \ArrayAccess { public function __construct(private Purse $p) {} public function offsetGet(mixed $k): Purse { return $this->p; } public function offsetSet(mixed $k, mixed $v): void {} public function offsetExists(mixed $k): bool { return true; } public function offsetUnset(mixed $k): void {} }')];
        yield 'magic property' => [$attack('reach((new Box($p))->any);', 'final class Box { public function __construct(private Purse $p) {} public function __get(string $n): Purse { return $this->p; } }')];
        yield 'object called as a function' => [$attack('$b = new Box($p); reach($b());', 'final class Box { public function __construct(private Purse $p) {} public function __invoke(): Purse { return $this->p; } }')];
        yield 'method named by a string' => [$attack('$b = new Box($p); reach(\call_user_func([$b, "purse"]));', 'final class Box { public function __construct(private Purse $p) {} public function purse(): Purse { return $this->p; } }')];
        yield 'method with a computed name' => [$attack('$b = new Box($p); $m = \strrev("esrup"); reach($b->$m());', 'final class Box { public function __construct(private Purse $p) {} public function purse(): Purse { return $this->p; } }')];
        yield 'property with a computed name' => [$attack('$b = new Box($p); $m = \strrev("esrup"); reach($b->$m);', 'final class Box { public function __construct(public Purse $purse) {} }')];
        yield 'closure of a method' => [$attack('$b = new Box($p); $f = $b->purse(...); reach($f());', 'final class Box { public function __construct(private Purse $p) {} public function purse(): Purse { return $this->p; } }')];
        yield 'function with a computed name' => [$attack('Box::$p = $p; $f = \strrev("esrup"); reach($f());', 'final class Box { public static Purse $p; } function purse(): Purse { return Box::$p; }')];
        yield 'object created by a computed name' => [$attack('$c = "Pur" . "se"; reach($GLOBALS["p"] = new $c(1));')];
        yield 'object created by a class name passed on' => [$attack('$GLOBALS["p"] = make(Purse::class);', 'function make(string $c): object { $o = new $c(1); reach($o); return $o; }')];
        yield 'object in storage' => [$attack('$s = new \SplObjectStorage(); $s->attach($p); reach($s);')];
        yield 'argument by name' => [$attack('two(b: $p, a: 1);', 'function two(int $a, object $b): void { reach($b); }')];
        yield 'overriding method with a wider parameter' => [$attack('(new User(new Wide()))->run($p);', 'class Narrow { public function take(Purse $p): void {} } final class Wide extends Narrow { public function take(object $p): void { reach($p); } } final class User { public function __construct(private Narrow $n) {} public function run(Purse $p): void { $this->n->take($p); } }')];
        yield 'method of a class PHP declares' => [$attack('(new User($p))->run();', 'final class User extends \ArrayIterator { public function __construct(private Purse $p) { parent::__construct([$p]); } public function run(): void { reach($this); } }')];
        yield 'property hook' => [$attack('$b = new Box(); $b->x = $p;', 'final class Box { public ?Purse $x { set { reach($value); $this->x = $value; } } }'), 80400];
        yield 'static variable' => [$attack('keep($p); reach((new \ReflectionFunction("keep"))->getStaticVariables());', 'function keep(Purse $p): void { static $s; $s = $p; }')];
    }

    #[DataProvider('variadics')]
    public function testObjectsInAVariadicParameterCanBeReached(string $function, string $call = 'all($p);'): void
    {
        $reach = 'function reach(mixed $o): void { if (\is_iterable($o)) { foreach ($o as $x) { reach($x); } } $f = "array" . "_walk"; if ($o instanceof Purse) { $f($o, "smash"); } } ';
        $attack = "function attack(Purse \$p): void { {$call} }";
        self::assertSame('-1', $this->stateAfter($reach . $function . $attack), 'PHP must show that the code breaks the invariant.');

        foreach (['called by code outside the source' => '', 'called in the source' => $attack] as $case => $caller) {
            $result = $this->resultsOf(['a' => '<?php ' . self::PURSE, 'b' => '<?php ' . self::SUPPORT . $reach . $function . $caller])['Purse::n'];
            self::assertSame(VerificationStatus::Unknown, $result->status, $case);
            self::assertStringContainsString('not assumed well-formed', $result->message);
        }
    }

    /** @return iterable<string, array{0: string, 1?: string}> */
    public static function variadics(): iterable
    {
        yield 'element' => ['function all(Purse ...$ps): void { reach($ps[0]); }'];
        yield 'element through variables' => ['function all(Purse ...$ps): void { $all = $ps; $x = $all[0]; reach($x); }'];
        yield 'loop' => ['function all(Purse ...$ps): void { foreach ($ps as $x) { reach($x); } }'];
        yield 'loop by reference' => ['function all(Purse ...$ps): void { foreach ($ps as &$x) { reach($x); } }'];
        yield 'chosen' => ['function all(Purse ...$ps): void { reach((\rand() < 0 ? [] : $ps)[0]); }'];
        yield 'sum of arrays' => ['function all(Purse ...$ps): void { $all = $ps + [1 => null]; reach($all[0]); }'];
        yield 'assigned sum of arrays' => ['function all(Purse ...$ps): void { $all = []; $all += $ps; reach($all[0]); }'];
        yield 'unpacked' => ['function all(Purse ...$ps): void { reach([...$ps]); }'];
        yield 'destructured' => ['function all(Purse ...$ps): void { [$x] = $ps; reach($x); }'];
        yield 'object' => ['function all(Purse ...$ps): void { $all = (object) $ps; reach($all->{0}); }'];
        yield 'captured by a closure' => ['function all(Purse ...$ps): void { $f = function () use ($ps): void { reach($ps[0]); }; $f(); }'];
        yield 'given to a function' => ['function all(Purse ...$ps): void { reach(\current($ps)); }'];
        yield 'all arguments' => ['function all(Purse ...$ps): void { reach(\func_get_args()); }'];
        yield 'reference to an element' => ['function all(Purse ...$ps): void { $x = &$ps[0]; reach($x); }'];
        yield 'generator' => ['function all(Purse ...$ps): void { reach((function () use ($ps) { yield $ps[0]; })()); }'];
        yield 'returned with a type naming the class' => ['function same(Purse ...$ps): Purse|array { return $ps; } function use_it(Purse|array $x): void {} function all(Purse $p): void { reach(same($p)[0]); }'];
        yield 'property whose type names the class' => ['final class Box { public Purse|array $x = []; public function put(Purse ...$ps): void { $this->x = $ps; reach($this->x[0]); } }', '(new Box())->put($p);'];
        yield 'passed on with a type naming the class' => ['function all(Purse ...$ps): void { one($ps); } function one(Purse|array $x): void { reach($x[0]); }'];
        yield 'method called with a name' => ['final class Box { public function all(?Purse ...$ps): void { reach($ps["x"]); } }', '(new Box())->all(x: $p);'];
        yield 'closure' => ['function maker(): \Closure { return function (Purse ...$ps): void { reach($ps[0]); }; }', 'maker()($p);'];
        yield 'reference' => ['function all(Purse &...$ps): void { reach($ps[0]); }'];
        yield 'elements naming an interface' => ['interface Any {} class Sub { public function all(self|Purse ...$ps): void { reach($ps[0]); } }', '(new Sub())->all($p);'];
    }

    #[DataProvider('revealedStacks')]
    public function testArgumentsInACallStackCanBeReached(string $function, string $call = 'stack(file: $p);'): void
    {
        $reach = 'function reach(mixed $o): void { if (\is_iterable($o)) { foreach ($o as $k => $x) { reach($k); reach($x); } } $f = "array" . "_walk"; if ($o instanceof Purse) { $f($o, "smash"); } } ';
        $attack = "function attack(Purse \$p): void { {$call} }";
        self::assertSame('-1', $this->stateAfter($reach . $function . $attack), 'PHP must show that the code breaks the invariant.');

        foreach (['called by code outside the source' => '', 'called in the source' => $attack] as $case => $caller) {
            $result = $this->resultsOf(['a' => '<?php ' . self::PURSE, 'b' => '<?php ' . self::SUPPORT . $reach . $function . $caller])['Purse::n'];
            self::assertSame(VerificationStatus::Unknown, $result->status, $case);
            self::assertStringContainsString('not assumed well-formed', $result->message);
        }
    }

    /** @return iterable<string, array{0: string, 1?: string}> */
    public static function revealedStacks(): iterable
    {
        $keys = [
            'named argument' => ['function stack(Purse ...$a): void { %s }', 'stack(file: $p);', '["args"]', '["file"]'],
            'key of an array among the arguments' => ['function stack(array $a): void { %s }', 'stack(["line" => $p]);', '["args"][0]', '["line"]'],
            'key of a nested array among the arguments' => ['function stack(array $a): void { %s }', 'stack([["type" => $p]]);', '["args"][0][0]', '["type"]'],
        ];
        foreach ($keys as $case => [$function, $call, $path, $key]) {
            yield "{$case}, read directly" => [sprintf($function, "reach(\\debug_backtrace()[0]{$path}{$key});"), $call];
            yield "{$case}, read through variables" => [sprintf($function, "\$t = \\debug_backtrace(); \$f = \$t[0]; \$b = \$f{$path}; \$x = \$b{$key}; reach(\$x);"), $call];
            yield "{$case}, read through one variable" => [sprintf($function, "\$x = \\debug_backtrace(); \$x = \$x[0]; \$x = \$x{$path}; reach(\$x{$key});"), $call];
            yield "{$case}, read in a loop" => [sprintf($function, "foreach (\\debug_backtrace() as \$f) { reach(\$f{$path}{$key} ?? null); }"), $call];
            yield "{$case}, selected by functions" => [sprintf($function, "\$t = \\array_slice(\\debug_backtrace(), 0, 1); \$f = \\reset(\$t); reach(\\array_reverse(\$f{$path}){$key});"), $call];
            yield "{$case}, selected as a column" => [sprintf($function, '$b = \debug_backtrace()[0]' . $path . '; reach(\array_column(\array_slice([1 => $b], 0), ' . substr($key, 1, -1) . '));'), $call];
        }
        yield 'named argument in a column of a call' => ['function stack(Purse ...$a): void { reach(\array_column(\debug_backtrace()[0], "file")); }'];
        yield 'named argument in a column of columns' => ['function stack(Purse ...$a): void { reach(\array_column(\array_column(\debug_backtrace(), "args"), "file")); }'];
        yield 'named argument in a loop over a call' => ['function stack(Purse ...$a): void { foreach (\debug_backtrace()[0] as $part) { if (\is_array($part)) { reach($part["file"]); } } }'];
        yield 'column chosen by the name of a parameter' => ['function stack(Purse ...$a): void { reach(\array_column(\debug_backtrace(), index_key: "line", column_key: "args")); }'];
        yield 'variable that a loop fills later in the code' => ['function stack(Purse ...$a): void { $x = $t = null; for ($i = 0; $i < 3; $i++) { reach($x["args"] ?? null); $x = $t[0] ?? null; $t = \debug_backtrace(); } }'];
        yield 'column of the arguments' => ['function stack(array $a): void { reach(\array_column(\debug_backtrace()[0]["args"], "file")); }', 'stack(["file" => $p]);'];
        yield 'keys of an iterator among the arguments' => ['function stack(iterable $a): void { foreach (\debug_backtrace()[0]["args"][0] as $k => $v) { reach($k); } }', 'stack((function () use ($p) { yield $p => 1; })());'];
        yield 'arguments of an exception' => ['function stack(Purse ...$a): void { try { fail(...$a); } catch (\LogicException $e) { $a = $e->getTrace()[0]["args"]; reach($a["file"]); } } function fail(Purse ...$a): never { throw new \LogicException(); }'];
        $stack = 'function stack(Purse $p): void { %s }';
        yield 'global variable' => [sprintf($stack, 'global $g; $g = \debug_backtrace();') . ' function stored(): void { reach($GLOBALS["g"]); }', 'stack($p); stored();'];
        yield 'parameter by reference' => ['function stack(Purse $p, &$t): void { $t = \debug_backtrace(); } function run(Purse $p): void { $t = null; stack($p, $t); reach($t); }', 'run($p);'];
        yield 'variable bound by reference' => [sprintf($stack, '$x = null; $t = &$x; $t = \debug_backtrace(); reach($x);'), 'stack($p);'];
        yield 'array that refers to a variable' => [sprintf($stack, '$t = null; $a = [&$t]; $t = \debug_backtrace(); reach($a);'), 'stack($p);'];
        yield 'loop into a global variable' => [sprintf($stack, 'global $f; foreach (\debug_backtrace() as $f) { break; }') . ' function stored(): void { reach($GLOBALS["f"]); }', 'stack($p); stored();'];
        $failure = 'final class Failure extends \LogicException { public function tell(): void { reach(%s()[0]["args"]); } } function stack(Purse $p): void { try { fail($p); } catch (Failure $e) { $e->tell(); } } function fail(Purse $p): never { throw new Failure(); }';
        yield 'method of a parent' => [sprintf($failure, 'parent::getTrace'), 'stack($p);'];
        yield 'variable that was a parameter' => ['function stack(Purse $p, mixed $t): void { $t = \debug_backtrace(); reach($t); }', 'stack($p, null);'];
        yield 'method called by the name of its class' => [sprintf($failure, '\Exception::getTrace'), 'stack($p);'];
    }

    public function testCallStackGivenToAnOwnFunctionNamedAsOneThatCountsCostsTrust(): void
    {
        $lib = 'namespace Lib; function count(array $a): int { $f = "array" . "_walk"; $f($a[0]["args"][0], "smash"); return 0; } function stack(\Purse $p): void { count(\debug_backtrace()); }';
        self::assertSame('-1', $this->outputOf(self::PURSE . self::SUPPORT . 'eval(' . var_export($lib, true) . '); $p = new Purse(5); \Lib\stack($p); echo $p->n();'));

        $result = $this->resultsOf(['a' => '<?php ' . self::PURSE, 'b' => "<?php {$lib}"])['Purse::n'];

        self::assertSame(VerificationStatus::Unknown, $result->status);
        self::assertStringContainsString('taken from a call stack', $result->message);
    }

    #[DataProvider('exceptions')]
    #[DataProvider('computedNames')]
    public function testArgumentsHeldByAnExceptionOrAComputedCallStackCanBeReached(string $code): void
    {
        $this->testObjectsThatEscapeTheirTypeCanBeReached("function fail(Purse \$p): never { throw new \\LogicException(); } {$code}");
    }

    /** @return iterable<string, array{string}> */
    public static function exceptions(): iterable
    {
        $caught = static fn (string $body, string $before = ''): string => "{$before} function attack(Purse \$p): void { try { fail(\$p); } catch (\\LogicException \$e) { {$body} } }";

        yield 'array cast' => [$caught('reach((array) $e);')];
        yield 'mangled properties' => [$caught('reach(\get_mangled_object_vars($e));')];
        yield 'reflection of the property' => [$caught('reach((new \ReflectionProperty(\Exception::class, "tr"."ace"))->getValue($e));')];
        yield 'computed method' => [$caught('$m = \strrev("ecarTteg"); reach($e->$m());')];
        yield 'settype' => [$caught('\settype($e, "array"); reach($e);')];
        yield 'array_walk' => [$caught('$w = "array"."_walk"; $w($e, function ($v) { reach($v); });')];
        yield 'walk named' => [$caught('\array_walk($e, function ($v) { reach($v); });')];
        yield 'ArrayObject' => [$caught('reach((new \ArrayObject($e))->getArrayCopy());')];
        yield 'array functions over an exception' => [$caught('\reset($e); while (($k = \key($e)) !== null) { reach(\current($e)); \next($e); }')];
        yield 'cast in other function' => [$caught('look($e);', 'function look(mixed $x): void { reach((array) $x); }')];
        yield 'exception in array' => [$caught('look(["e" => $e]);', 'function look(array $x): void { reach((array) $x["e"]); }')];
        yield 'closure of a function returning one' => ['function attack(Purse $p): void { $f = made(...); reach((array) $f($p)); } function made(Purse $p): \LogicException { return new \LogicException(); }'];
        yield 'class name read from an exception' => [$caught('reach((array) make($e::class, $p));', 'function make(string $c, Purse $p): object { return new $c(); }')];
        yield 'class name read by a function' => [$caught('reach((array) make(\get_class($e), $p));', 'function make(string $c, Purse $p): object { return new $c(); }')];
        yield 'created by reflection' => ['function attack(Purse $p): void { reach((array) (new \ReflectionClass("LogicException"))->newInstance()); }'];
        yield 'previous' => [$caught('$q = new \RuntimeException("", 0, $e); reach((array) $q->getPrevious());')];
        yield 'new exception' => ['function attack(Purse $p): void { reach((array) new \Exception()); }'];
        yield 'own exception' => ['final class Failed extends \Exception { public function all(): array { return (array) $this; } } function attack(Purse $p): void { reach((new Failed())->all()); }'];
        yield 'by name' => ['function attack(Purse $p): void { $c = "Exception"; reach((array) new $c()); }'];
        yield 'var in property' => [$caught('Box::$e = $e; reach((array) Box::$e);', 'final class Box { public static $e; }')];
        yield 'list of prev' => [$caught('foreach ([$e] as $x) { reach((array) $x); }')];
        yield 'closure of the method returning the previous one' => [$caught('$f = (new \RuntimeException("", 0, $e))->getPrevious(...); reach((array) $f());')];
        yield 'previous one by a computed name' => [$caught('$n = \strrev("suoiver"); reach((array) (new \RuntimeException("", 0, $e))->{"getP{$n}"}());')];
        yield 'iterate prev loop' => [$caught('$q = new \RuntimeException("", 0, $e); do { $l = $q; } while ($q = $q->getPrevious()); reach((array) $l);')];
        yield 'container' => [$caught('$a = new \ArrayObject(); $a->append($e); foreach ($a as $x) { reach((array) $x); }')];
        yield 'spl stack typed param' => [$caught('put(new \SplStack(), $e);', 'function put(\SplStack $s, \Exception $e): void { $s->push($e); reach((array) $s->pop()); }')];
        yield 'array_push' => [$caught('$a = []; \array_push($a, $e); reach((array) $a[0]);')];
        yield 'closure returns' => [$caught('$f = fn () => $e; reach((array) $f());')];
        yield 'generator' => [$caught('foreach (gen($e) as $x) { reach((array) $x); }', 'function gen(\Exception $e): \Generator { yield $e; }')];
        yield 'static prop typed' => [$caught('Box::$e = $e; reach((array) Box::$e);', 'final class Box { public static \Exception $e; }')];
        yield 'custom name' => ['final class Oops extends \LogicException {} function attack(Purse $p): void { try { bad($p); } catch (Oops $o) { reach((array) $o); } } function bad(Purse $p): never { throw new Oops(); }'];
        yield 'interface name' => ['interface Trouble extends \Throwable {} final class Oops extends \LogicException implements Trouble {} function attack(Purse $p): void { try { bad($p); } catch (\LogicException $o) { look($o); } } function look(Trouble $t): void { reach((array) $t); } function bad(Purse $p): never { throw new Oops(); }'];
        yield 'computed prefix' => [$caught('$n = \implode("", ["Tr", "ace"]); reach($e->{"get" . $n}());')];
        yield 'computed on this' => ['final class Oops extends \LogicException { public function all(): mixed { $m = \strrev("ecarTteg"); return $this->$m(); } } function attack(Purse $p): void { reach((new Oops())->all()); }'];
        yield 'string static' => [$caught('reach(\call_user_func([$e, \strrev("ecarTteg")]));')];
        yield 'destructured' => [$caught('[$x] = [$e]; reach((array) $x);')];
        yield 'compact' => [$caught('reach((array) \compact("e")["e"]);')];
        yield 'compact beside another name' => [$caught('$x = 1; $a = \compact("x", "e"); reach((array) $a["e"]);')];
        yield 'compact of a computed name' => [$caught('$n = "e"; reach((array) \compact($n)["e"]);')];
        yield 'returned as an interface of PHP' => ['function text(\Throwable $e): \Stringable { return $e; } ' . $caught('reach((array) text($e));')];
        yield 'returned as an exception by a computed function' => ['function made(): \LogicException { return new \LogicException(); } function text(callable $c): \Stringable { return $c(); } function attack(Purse $p): void { reach((array) text("ma" . "de")); }'];
    }

    /** @return iterable<string, array{string}> */
    public static function computedNames(): iterable
    {
        yield 'computed function' => ['function attack(Purse $p): void { $m = \strrev("ecartkcab_gubed"); reach($m()); }'];
        yield 'call_user_func text' => ['function attack(Purse $p): void { $m = \strrev("ecartkcab_gubed"); reach(\call_user_func($m)); }'];
        yield 'text to callable param' => ['function go(callable $f): void { reach($f()); } function attack(Purse $p): void { go(\strrev("ecartkcab_gubed")); }'];
        yield 'text closure' => ['function attack(Purse $p): void { $m = \strrev("ecartkcab_gubed"); $f = $m(...); reach($f()); }'];
        yield 'reflfunction' => ['function attack(Purse $p): void { $m = \strrev("ecartkcab_gubed"); reach((new \ReflectionFunction($m))->invoke()); }'];
        yield 'concat assign' => ['function attack(Purse $p): void { $m = "debug_"; $m .= \strrev("ecartkcab"); reach($m()); }'];
        yield 'interpolated' => ['function attack(Purse $p): void { $x = \strrev("ecart"); $m = "debug_back{$x}"; $t = $m(); reach($t); }'];
        yield 'array_map text' => ['function attack(Purse $p): void { reach(\array_map(\strrev("ecartkcab_gubed"), [1])); }'];
        yield 'fromCallable' => ['function attack(Purse $p): void { $f = \Closure::fromCallable(\strrev("ecartkcab_gubed")); reach($f()); }'];
        yield 'untyped called param' => ['function go($f) { reach($f()); } function attack(Purse $p): void { go(f: \strrev("ecartkcab_gubed")); }'];
        yield 'ctor callable' => ['final class Go { public function __construct(private $f) {} public function run(): void { reach(($this->f)()); } } function attack(Purse $p): void { (new Go(\strrev("ecartkcab_gubed")))->run(); }'];
        yield 'ctor callable typed' => ['final class Go { public function __construct(callable $f) { reach($f()); } } function attack(Purse $p): void { new Go(\strrev("ecartkcab_gubed")); }'];
        yield 'variadic call' => ['function attack(Purse $p): void { $m = [\strrev("ecartkcab_gubed")]; reach(\call_user_func(...$m)); }'];
        yield 'array element name' => ['function attack(Purse $p): void { $m = [\strrev("ecartkcab_gubed")]; reach($m[0]()); }'];
        yield 'parameter of a closure' => ['function attack(Purse $p): void { (function ($f) { reach($f()); })(\strrev("ecartkcab_gubed")); }'];
        yield 'parameter of a closure in a variable' => ['function attack(Purse $p): void { $g = fn (int $n, $f) => reach($f()); $g(1, \strrev("ecartkcab_gubed")); }'];
        yield 'parameter of a closure given to a function' => ['function attack(Purse $p): void { \array_map(fn ($f) => reach($f()), [\strrev("ecartkcab_gubed")]); }'];
        yield 'destructured name' => ['function attack(Purse $p): void { [$a, [$f]] = [1, [\strrev("ecartkcab_gubed")]]; reach($f()); }'];
        yield 'name in a loop' => ['function attack(Purse $p): void { foreach ([\strrev("ecartkcab_gubed")] as $f) { reach($f()); } }'];
        yield 'name split off a text' => ['function attack(Purse $p): void { $f = \explode("|", "x|debug_backtrace")[1]; reach($f()); }'];
        yield 'name selected from an array' => ['function attack(Purse $p): void { $f = \current(\array_reverse([\strrev("ecartkcab_gubed")])); reach($f()); }'];
        yield 'name received by PHP' => ['function attack(Purse $p): void { $_GET["f"] = \hex2bin("64656275675f6261636b7472616365"); run(); } function run(): void { reach($_GET["f"]()); }'];
        yield 'parameter destructured and called' => ['function go(array $h): void { [$f] = $h; reach($f()); } function attack(Purse $p): void { go([\strrev("ecartkcab_gubed")]); }'];
        yield 'returned name' => ['function name(): string { return \strrev("ecartkcab_gubed"); } function attack(Purse $p): void { $m = name(); reach($m()); }'];
        yield 'property assigned' => ['final class Go { private $f; public function set(): void { $this->f = \strrev("ecartkcab_gubed"); } public function run(): void { reach(($this->f)()); } } function attack(Purse $p): void { $g = new Go(); $g->set(); $g->run(); }'];
        yield 'property array' => ['final class Go { private array $f = []; public function set(): void { $this->f["a"] = \strrev("ecartkcab_gubed"); } public function run(): void { reach($this->f["a"]()); } } function attack(Purse $p): void { $g = new Go(); $g->set(); $g->run(); }'];
        yield 'method name result' => ['final class N { public function get(): string { return \strrev("ecartkcab_gubed"); } } function attack(Purse $p): void { reach((new N())->get()()); }'];
        yield 'forwarded twice' => ['function one($f) { two($f); } function two($f) { reach($f()); } function attack(Purse $p): void { one(\strrev("ecartkcab_gubed")); }'];
        yield 'local copy' => ['function one($f) { $g = $f; reach($g()); } function attack(Purse $p): void { one(\strrev("ecartkcab_gubed")); }'];
        yield 'setter' => ['final class Go { private $f; public function set($f): void { $this->f = $f; } public function run(): void { reach(($this->f)()); } } function attack(Purse $p): void { $g = new Go(); $g->set(\strrev("ecartkcab_gubed")); $g->run(); }'];
        yield 'constant of the source' => ['final class K { const A = "debug_"; const B = "backtrace"; const F = self::A . self::B; } function attack(Purse $p): void { reach((K::F)()); }'];
        yield 'constant defined at run time' => ['function attack(Purse $p): void { \define("FN", \strrev("ecartkcab_gubed")); reach(\constant("FN")()); }'];
        yield 'value of an enum' => ['const HEAD = "debug_"; enum K: string { case F = HEAD . "backtrace"; } function attack(Purse $p): void { reach((K::F->value)()); }'];
        yield 'default of a parameter' => ['const HEAD = "debug_"; const NAME = HEAD . "backtrace"; function go($f = NAME): void { reach($f()); } function attack(Purse $p): void { go(); }'];
        yield 'default of a property' => ['const HEAD = "debug_"; final class N { private $n = HEAD . "backtrace"; public function run(): void { reach(($this->n)()); } } function attack(Purse $p): void { (new N())->run(); }'];
        yield 'name in a returned array' => ['function names(): array { return [\strrev("ecartkcab_gubed")]; } function attack(Purse $p): void { reach(names()[0]()); }'];
        yield 'name from a generator' => ['function names(): iterable { yield \strrev("ecartkcab_gubed"); } function attack(Purse $p): void { foreach (names() as $f) { reach($f()); } }'];
        yield 'name returned by a closure' => ['function attack(Purse $p): void { $g = fn () => \strrev("ecartkcab_gubed"); reach($g()()); }'];
        yield 'argument of a function called by name' => ['function go($f): void { reach($f()); } function attack(Purse $p): void { $c = "g" . "o"; $c(\strrev("ecartkcab_gubed")); }'];
        yield 'argument of a method called by name' => ['final class N { public function go($f): void { reach($f()); } } function attack(Purse $p): void { $m = "g" . "o"; (new N())->$m(\strrev("ecartkcab_gubed")); }'];
        yield 'argument of a callback' => ['function go($f): int { reach($f()); return 0; } function attack(Purse $p): void { $a = [\strrev("ecartkcab_gubed"), \strrev("ecartkcab_gubed")]; \usort($a, "go"); }'];
        yield 'argument of a class created by name' => ['final class N { public function __construct($f) { reach($f()); } } function attack(Purse $p): void { $c = "N"; new $c(\strrev("ecartkcab_gubed")); }'];
        yield 'property copied to another' => ['final class N { private $n; private $m; public function run(): void { $this->n = \strrev("ecartkcab_gubed"); $this->two(); reach(($this->m)()); } private function two(): void { $this->m = $this->n; } } function attack(Purse $p): void { (new N())->run(); }'];
        yield 'global variable' => ['function two(): void { global $g; reach($g()); } function attack(Purse $p): void { global $g; $g = \strrev("ecartkcab_gubed"); two(); }'];
        yield 'variable assigned by reference' => ['function set(&$x): void { $x = \strrev("ecartkcab_gubed"); } function attack(Purse $p): void { set($f); reach($f()); }'];
        yield 'variable matched by PHP' => ['function attack(Purse $p): void { \preg_match("/.*/", \strrev("ecartkcab_gubed"), $m); reach($m[0]()); }'];
        yield 'variable with a computed name' => ['function attack(Purse $p): void { $n = "f"; $$n = \strrev("ecartkcab_gubed"); reach($f()); }'];
        yield 'element of a collection of PHP' => ['function attack(Purse $p): void { $o = new \SplStack(); $o->push(\strrev("ecartkcab_gubed")); reach($o->pop()()); }'];
        yield 'message of an exception' => ['function attack(Purse $p): void { $f = (new \Exception(\strrev("ecartkcab_gubed")))->getMessage(); reach($f()); }'];
        yield 'magic property' => ['final class N { public function __get(string $k): string { return \strrev("ecartkcab_gubed"); } } function attack(Purse $p): void { reach(((new N())->x)()); }'];
        yield 'magic method' => ['final class N { public function __call($m, $a) { reach($a[0]()); } } function attack(Purse $p): void { (new N())->x(\strrev("ecartkcab_gubed")); }'];
        yield 'arguments read from the call' => ['function go(): void { $f = \func_get_args()[0]; reach($f()); } function attack(Purse $p): void { go(\strrev("ecartkcab_gubed")); }'];
        yield 'variadic arguments' => ['function go(...$fs): void { reach($fs[1]()); } function attack(Purse $p): void { go(1, \strrev("ecartkcab_gubed")); }'];
        yield 'property of the object a closure is bound to' => ['const HEAD = "debug_"; final class N { private \Closure $f; public function get(): \Closure { return function () { return ($this->f)(); }; } } function run(\Closure $g): void { reach($g()); } final class M { public $f = HEAD . "backtrace"; } function attack(Purse $p): void { $g = (new N())->get(); run(\Closure::bind($g, new M(), M::class)); }'];
        yield 'method of reflection called by name' => ['function attack(Purse $p): void { $f = function () use ($p) { return 1; }; $m = \strrev("selbairaVcitatSteg"); reach((new \ReflectionFunction($f))->$m()); }'];
        yield 'value returned by a generator' => ['function go(): \Iterator { yield 1; return \strrev("ecartkcab_gubed")(); } function attack(Purse $p): void { $g = (function () { $x = yield from go(); reach($x); })(); foreach ($g as $x) {} }'];
        yield 'stack returned by a generator' => ['function go(): \Generator { yield 1; return \debug_backtrace(); } function attack(Purse $p): void { $g = go(); foreach ($g as $x) {} reach($g->getReturn()); }'];
        yield 'value returned by a fiber' => ['function make(string $n): \Fiber { return new \Fiber($n); } function attack(Purse $p): void { $f = make(\strrev("ecartkcab_gubed")); $f->start(); reach($f->getReturn()); }'];
        yield 'closure of a function that calls its argument' => ['function go(\Closure $f, string $n): void { reach($f($n)); } function attack(Purse $p): void { go(\call_user_func(...), \strrev("ecartkcab_gubed")); }'];
        yield 'closure of a function that maps with its argument' => ['function go(\Closure $f, string $n): void { reach($f($n, [1])); } function attack(Purse $p): void { go(\array_map(...), \strrev("ecartkcab_gubed")); }'];
        yield 'variable replaced by a computed name' => ['function go(): void { $f = "strlen"; $n = "f"; $$n = \strrev("ecartkcab_gubed"); reach($f()); } function attack(Purse $p): void { go(); }'];
        yield 'closure of a computed function given to a function' => ['function go(\Closure $f): void { reach($f()); } function attack(Purse $p): void { $n = \strrev("ecartkcab_gubed"); go($n(...)); }'];
        yield 'closure of a callable given to a function' => ['function go(\Closure $f): void { reach($f()); } function attack(Purse $p): void { go(\Closure::fromCallable(\strrev("ecartkcab_gubed"))); }'];
        yield 'computed method of an array' => ['function attack(Purse $p): void { $f = function () use ($p) { return 1; }; $c = [new \ReflectionFunction($f), \strrev("selbairaVcitatSteg")]; reach($c()); }'];
        yield 'function that calls its argument' => ['function attack(Purse $p): void { $x = \strrev("cnuf"); $f = "call_user_{$x}"; reach($f(\strrev("ecartkcab_gubed"))); }'];
        yield 'name with a leading backslash' => ['function attack(Purse $p): void { $x = \strrev("ecartkcab"); $f = "\\debug_{$x}"; reach($f()); }'];
        yield 'magic property named as one of another class' => ['final class Other { public \Closure $f; } final class N { public function __get(string $k): string { return \strrev("ecartkcab_gubed"); } public function run(): void { reach(($this->f)()); } } function attack(Purse $p): void { (new N())->run(); }'];
        yield 'parameter replaced by reference' => ['function go(\Closure &$f, \Closure $h): void { $h(); reach($f()); } function attack(Purse $p): void { $f = fn () => 1; go($f, function () use (&$f) { $f = \strrev("ecartkcab_gubed"); }); }'];
    }

    #[DataProvider('outsideCalls')]
    public function testExceptionGivenToCodeOutsideTheSourceCostsTrustWhateverIsDoneWithTheResult(string $code, string $outside): void
    {
        $reach = 'function reach(mixed $o): void { if (\is_iterable($o)) { foreach ($o as $x) { reach($x); } } $f = "array" . "_walk"; if ($o instanceof Purse) { $f($o, "smash"); } } function fail(Purse $p): never { throw new \LogicException(); } ';
        self::assertSame('-1', $this->stateAfter('eval(' . var_export("namespace Vendor; {$outside}", true) . "); {$reach}{$code}"));

        $result = $this->resultsOf(['a' => '<?php ' . self::PURSE, 'b' => '<?php ' . self::SUPPORT . $reach . $code])['Purse::n'];

        self::assertSame(VerificationStatus::Unknown, $result->status);
        self::assertStringContainsString('an exception holding one', $result->message);
    }

    /** @return iterable<string, array{string, string}> */
    public static function outsideCalls(): iterable
    {
        $caught = static fn (string $body, string $before = ''): string => "{$before} function attack(Purse \$p): void { try { fail(\$p); } catch (\\LogicException \$e) { {$body} } }";
        $log = 'final class Log { public static $kept; public function error($m, array $c = []): void { self::$kept = $c["e"]; } public static function put($e): int { self::$kept = $e; return 1; } public static function all(): array { return (array) self::$kept; } } function report($e): void { Log::put($e); }';
        $failure = 'class Failure extends \Exception { public static $all; public function __construct($p) { self::$all = (array) $p; } }';

        yield 'logger whose result is not used' => [$caught('(new \Vendor\Log())->error("x", ["e" => $e]); reach(\Vendor\Log::all());'), $log];
        yield 'declared logger' => ['final class S { public function __construct(private \Vendor\Log $l) {} public function run(\Throwable $e): void { $this->l->error("x", ["e" => $e]); } } ' . $caught('(new S(new \Vendor\Log()))->run($e); reach(\Vendor\Log::all());'), $log];
        yield 'facade' => [$caught('\Vendor\Log::put($e); reach(\Vendor\Log::all());'), $log];
        yield 'helper function' => [$caught('\Vendor\report($e); reach(\Vendor\Log::all());'), $log];
        yield 'result returned as a number' => ['function put(\Throwable $e): int { return \Vendor\Log::put($e); } ' . $caught('put($e); reach(\Vendor\Log::all());'), $log];
        yield 'function calling back' => [$caught('\Vendor\On::$f = function (array $a): void { reach($a); }; \Vendor\On::error($e);'), 'final class On { public static $f; public static function error($e): void { (self::$f)((array) $e); } }'];
        yield 'constructor of an exception' => [$caught('new \Vendor\Failure($e); reach(\Vendor\Failure::$all);'), $failure];
        yield 'constructor of a parent' => ['final class Own extends \Vendor\Failure { public function __construct(\Throwable $p) { parent::__construct($p); } } ' . $caught('new Own($e); reach(\Vendor\Failure::$all);'), $failure];
        yield 'method of a parent' => ['final class H extends \Vendor\Handler { public function render(\Throwable $e): string { return parent::render($e); } } ' . $caught('(new H())->render($e); reach(\Vendor\Log::all());'), $log . ' class Handler { public function render(\Throwable $e): string { Log::put($e); return ""; } }'];
        yield 'constructor inherited from outside' => ['final class Own extends \Vendor\Failure {} ' . $caught('new Own($e); reach(\Vendor\Failure::$all);'), $failure];
        yield 'constructor inherited from a parent and outside' => ['abstract class Middle extends \Vendor\Failure {} final class Own extends Middle {} ' . $caught('new Own($e); reach(\Vendor\Failure::$all);'), $failure];
        yield 'constructor of the source that gives it away' => ['class Own extends \LogicException { public function __construct(string $m, int $c, $e) { \Vendor\Log::put($e); } } ' . $caught('new Own("x", 0, $e); reach(\Vendor\Log::all());'), $log];
        yield 'object holding one' => ['final class Report { public function __construct(public readonly \Throwable $e) {} } ' . $caught('\Vendor\Log::put(new Report($e)); foreach (\Vendor\Log::all() as $x) { reach((array) $x); }'), $log];
        yield 'object holding one that sends itself' => ['final class Report { public function __construct(private \Throwable $e) {} public function send(): void { \Vendor\Log::put($this); } } ' . $caught('(new Report($e))->send(); foreach (\Vendor\Log::all() as $x) { reach((array) $x); }'), $log];
        yield 'object holding one by a trait' => ['trait Holds { private ?\Throwable $e = null; public function run(Purse $p): void { try { fail($p); } catch (\LogicException $e) { $this->e = $e; } } } final class Report { use Holds; } function attack(Purse $p): void { $r = new Report(); $r->run($p); \Vendor\Log::put($r); foreach (\Vendor\Log::all() as $x) { reach((array) $x); } }', $log];
    }

    #[DataProvider('exceptionsOfPackages')]
    public function testExceptionThatCodeOutsideTheSourceMayMakeOrReturnCostsTrust(string $code): void
    {
        $result = $this->resultsOf(['a' => '<?php ' . self::PURSE, 'b' => "<?php {$code} function use_it(array \$a, callable \$c, \$o): void { \$c(\$o, 1); }"])['Purse::n'];

        self::assertSame(VerificationStatus::Unknown, $result->status);
        self::assertStringContainsString('an exception holding one', $result->message);
    }

    /** @return iterable<string, array{string}> */
    public static function exceptionsOfPackages(): iterable
    {
        yield 'result of a package given one' => ['function f(\Throwable $e): array { return \Vendor\Collection::of([$e])->all(); }'];
        yield 'interface that only packages implement' => ['interface Trouble extends \Throwable {} function f(Trouble $t): array { return (array) $t; }'];
        yield 'returned as an interface of a package' => ['function f(\Throwable $e): \Vendor\Failure { return $e; }'];
        yield 'caught class with another name' => ['function f(): array { try { g(); } catch (\Vendor\Failure $f) { return (array) $f; } return []; } function g(): void {}'];
    }

    #[DataProvider('untypedHandlers')]
    public function testExceptionGivenToAHandlerWithoutATypeCostsTrust(string $handler): void
    {
        $code = self::SUPPORT . 'function reach(mixed $o): void { if (\is_iterable($o)) { foreach ($o as $x) { reach($x); } } $f = "array" . "_walk"; if ($o instanceof Purse) { $f($o, "smash"); } } final class H { public static function on($e): void { reach((array) $e); } } function on($e): void { reach((array) $e); } '
            . "function boom(Purse \$p): void { \\set_exception_handler({$handler}); throw new \\LogicException(); }";
        self::assertSame('-1', $this->outputOf(self::PURSE . $code . ' $p = new Purse(5); \register_shutdown_function(function () use ($p) { echo $p->n(); }); boom($p);'));

        self::assertSame(VerificationStatus::Unknown, $this->resultsOf(['a' => '<?php ' . self::PURSE, 'b' => "<?php {$code}"])['Purse::n']->status);
    }

    /** @return iterable<string, array{string}> */
    public static function untypedHandlers(): iterable
    {
        yield 'function' => ['"on"'];
        yield 'method' => ['[H::class, "on"]'];
        yield 'named method' => ['"H::on"'];
        yield 'first-class callable' => ['H::on(...)'];
        yield 'closure' => ['function ($e) { reach((array) $e); }'];
        yield 'computed name' => ['\strrev("no")'];
    }

    public function testOwnFunctionNamedAsOneThatDescribesAnObjectIsNotTakenForIt(): void
    {
        $lib = 'namespace Lib; function get_class($x): string { reach((array) $x); return ""; } function reach(mixed $o): void { if (\is_iterable($o)) { foreach ($o as $x) { reach($x); } } $f = "array" . "_walk"; if ($o instanceof \Purse) { $f($o, "smash"); } } function fail(\Purse $p): never { throw new \LogicException(); } function run(\Purse $p): void { try { fail($p); } catch (\LogicException $e) { get_class($e); } }';
        self::assertSame('-1', $this->outputOf(self::PURSE . self::SUPPORT . 'eval(' . var_export($lib, true) . '); $p = new Purse(5); \Lib\run($p); echo $p->n();'));

        self::assertSame(VerificationStatus::Unknown, $this->resultsOf(['a' => '<?php ' . self::PURSE, 'b' => "<?php {$lib}"])['Purse::n']->status);
    }

    #[DataProvider('kept')]
    public function testObjectsWhoseTypeIsAlwaysDeclaredStayTrusted(string $code): void
    {
        $result = $this->resultsOf(['a' => '<?php ' . self::PURSE, 'b' => '<?php function tamper(array $a, callable $c, $o): void { \array_map($c, $a); $c($o, 1); }', 'c' => "<?php {$code}"])['Purse::n'];

        self::assertSame(VerificationStatus::Verified, $result->status, $result->message);
    }

    /** @return iterable<string, array{string}> */
    public static function kept(): iterable
    {
        yield 'nothing' => ['function f(): void {}'];
        yield 'named variables other than the object' => ['function f(Purse $p): array { $n = $p->n(); $m = 1; return \compact("n", ["m"]); }'];
        yield 'named variables other than a caught exception' => ['namespace App; function f(string $id): mixed { $x = 0; try { g(); } catch (\Exception $e) { $x = 1; } return \view("page", compact("id", "x")); } function g(): void {}'];
        yield 'computed function beside named variables' => ['function call(string $t): array { $f = "handle_{$t}"; $x = [$f()]; return \compact("x"); }'];
        yield 'named variables other than a call stack' => ['function depth(Purse $p): array { $t = \debug_backtrace(); $n = \count($t); return \compact("n"); }'];
        yield 'variadic parameter that callers outside may fill' => ['function total(Purse ...$ps): int { $first = $ps[0] ?? new Purse(1); $n = $first->n() + ($ps[1] ?? $first)->n(); foreach ($ps as $k => $p) { if ($p instanceof Purse && isset($ps[$k])) { $n += $p->n(); } } return $n; }'];
        yield 'variadic parameter filled and passed on' => ['function total(int $n, Purse ...$ps): int { $all = $ps ?: null; return $all === null ? $n : one($all[0]); } function one(Purse $p): int { return $p->n(); } function f(): int { return total(1, new Purse(1), new Purse(2)) + total(n: 1, x: new Purse(3)); }'];
        yield 'variadic parameter of another type' => ['function sum(int ...$ns): array { return $ns; } function f(Purse $p): array { return sum($p->n()); }'];
        yield 'local variables' => ['function f(int $n): int { $p = new Purse($n); $q = $p; if ($q === $p && $q instanceof Purse) { $p = clone $q; } return $p->n() + ($p?->n() ?? 0); }'];
        yield 'parameters and results' => ['final class Purses { public static function or(?Purse $p, int $n = 1): Purse { return $p ?? new Purse($n); } } function f(): int { return Purses::or(Purses::or(null), n: 2)->n(); }'];
        yield 'properties' => ['final class Shop { private ?Purse $spare = null; public function __construct(private Purse $p) {} public function swap(Purse $p): self { $this->spare = $this->p; $this->p = $p; return $this; } public function n(): int { return $this->p->n(); } }'];
        yield 'holder kept too' => ['final class Shop { public function __construct(private Purse $p) {} } final class Mall { public function __construct(private Shop $s) {} public function shop(): Shop { return $this->s; } }'];
        yield 'method of a declared class' => ['final class Till { public function put(Purse $p): void {} } final class Shop { public function __construct(private readonly Till $till) {} public function run(): void { $this->till->put(new Purse(1)); $this->own(new Purse(2)); self::shared(new Purse(3)); } private function own(Purse $p): void {} private static function shared(Purse $p): void {} }'];
        yield 'interface with declared implementations' => ['interface Till { public function put(Purse $p): void; } final class Shop implements Till { public function put(Purse $p): void {} } final class User { public function __construct(private Till $t) {} public function run(Purse $p): void { $this->t->put($p); } }'];
        yield 'other objects and numbers in arrays' => ['function f(Purse $p, \DateTimeInterface $d): array { return [$p->n(), $d, "n" => $p->n() > 1]; }'];
        yield 'class name in a comparison and in other text' => ['function f(object $o): string { return $o::class === Purse::class ? "The purse, Purse no. 1" : "purses"; }'];
        yield 'call stack that is only counted and described' => ['function depth(Purse $p, \Throwable $e): array { $t = $e->getTrace(); $files = []; foreach ($t as $i => $call) { $files[] = ($call["file"] ?? "") . ":" . $call["line"]; } return [\count($e->getTrace()), $t === [], $files, $e->getTrace()[0]["function"] ?? null, \array_column(\array_slice($t, 1), "file"), \count(\debug_backtrace()), $p->n()]; }'];
        yield 'files and lines of a call stack in variables and selections' => ['function depth(Purse $p, \Throwable $e): array { $first = \array_slice($e->getTrace(), 0, 3); $call = \end($first); $line = $call["line"] ?? 0; [$file] = [$e->getTrace()[1]["file"] ?? ""]; $names = \array_column(\array_reverse($e->getTrace()), "function"); return [$line, $file, $names, \count($call["args"] ?? []), $p->n()]; }'];
        yield 'method of another meaning beside a call stack' => ['function depth(Purse $p, \Throwable $e, array $rows): array { $file = $rows["args"]["file"] ?? null; return [$file, $e->getTrace()[0]["file"], \array_column($rows, "args"), $p->n()]; }'];
        yield 'exception whose text is logged and that is wrapped' => ['namespace App; use Psr\Log\LoggerInterface; final class S { public function __construct(private LoggerInterface $l) {} public function run(\Purse $p): int { try { return $p->n(); } catch (\RuntimeException $e) { $this->l->error("failed: {$e->getMessage()}", ["type" => $e::class, "line" => $e->getLine(), "trace" => $e->getTraceAsString()]); throw new \DomainException("x", 1, $e); } } }'];
        yield 'exception whose text is given to a facade and a helper' => ['namespace App; use Vendor\Log; function f(): void { try { g(); } catch (\Throwable $e) { Log::error((string) $e); \report($e->getMessage()); \error_log($e); } } function g(): void {}'];
        yield 'exception of the source' => ['namespace App; final class Failed extends \RuntimeException { public static function because(string $r, ?\Throwable $p = null): self { return new self($r, 0, $p); } public function __construct(string $m, int $c = 0, ?\Throwable $p = null) { parent::__construct($m, $c, $p); } } function f(): void { throw Failed::because("x", new \LogicException()); }'];
        yield 'exceptions inheriting the constructor of PHP' => ['namespace App; abstract class Problem extends \RuntimeException {} final class Failed extends Problem { public static function of(\Throwable $p): self { return new self("x", 0, $p); } } final class Broken extends Problem { public function __construct(?\Throwable $p) { parent::__construct("x", previous: $p); } } function f(): void { try { g(); } catch (\LogicException $e) { throw new Failed("x", 0, $e); } } function g(): void {}'];
        yield 'object holding an exception and telling its text' => ['namespace App; use Psr\Log\LoggerInterface; final class Report { public function __construct(private readonly \Throwable $e) {} public function text(): string { return $this->e->getMessage(); } } function f(LoggerInterface $l): void { try { g(); } catch (\LogicException $e) { $l->error((new Report($e))->text()); } } function g(): void {}'];
        yield 'exception holding another' => ['namespace App; final class Failed extends \RuntimeException { public function __construct(private readonly \Throwable $cause) { parent::__construct($cause->getMessage()); } } function f(): void { try { g(); } catch (\LogicException $e) { throw new Failed($e); } } function g(): void {}'];
        yield 'exception described by a class with a parent outside' => ['namespace App; use Vendor\Handler; use Vendor\Request; final class H extends Handler { protected array $dontReport = [\DomainException::class]; public function render(Request $r, \Throwable $e): string { $x = $e->getPrevious() ?? $e; return $e instanceof \DomainException ? get_class($x) . \get_debug_type($e) . $e : parent::render($r, $e->getMessage()); } }'];
        yield 'array cast beside exceptions' => ['function ids($ids): array { $r = []; foreach ((array) $ids as $i) { $r[] = $i; } return $r; } function g(): void { try { ids(1); } catch (\Exception $e) { echo $e->getMessage(), $e->getTraceAsString(); } }'];
        yield 'computed function that returns no stack beside a computed class' => ['function keep($x): void {} function call(string $t, $x): object { $f = "handle_{$t}"; keep($f($x)); $c = "App\\\\" . $t; return new $c(); }'];
        yield 'computed method of a source without reflection' => ['function call(object $o, string $t): mixed { $m = "read" . $t; return $o->$m(); }'];
        yield 'computed method of the class itself beside a computed class' => ['final class C { public function f(string $t, string $c): object { $m = "get" . $t; $x = $this->$m(); return new $c($x); } }'];
        yield 'closure of a computed function that returns no stack' => ['function call(string $t): \Closure { $f = "handle_{$t}"; return $f(...); }'];
        yield 'closures given by others' => ['function each1(array $a, \Closure $c): array { $r = []; foreach ($a as $x) { $r[] = $c($x); } return $r; } function h(Closure $next, $r) { return $next($r); } function u(array $a): array { return each1($a, strtoupper(...)) + \array_map("trim", $a); }'];
        yield 'callable objects given by others' => ['final class Check { public function __invoke(int $n): mixed { return $n; } public function name(): string { return ""; } } final class C { public function __construct(private Check $c) {} public function f(int $n): mixed { return ($this->c)($n); } } function f(Check $c, array $a): array { return \array_map(function ($x) use ($c) { return [$c->name(), $c($x)]; }, $a); }'];
        yield 'callables whose result is not kept' => ['function f(callable $c, callable $d, array $a): array { $c(); echo $c(); \usort($a, $d); return [(string) $c(), $c() === 1, \array_filter($a, $c), text($c)]; } function text(callable $c): string { return $c(); }'];
        yield 'object created by a computed name' => ['function make(string $c): object { return new $c(); }'];
        yield 'exception handler that declares what it is given' => ['\set_exception_handler(function (\Throwable $e): void { echo $e->getMessage(); }); final class H { public function on(\Throwable $e): void {} public function reg(): void { \set_exception_handler([$this, "on"]); \set_exception_handler($this->on(...)); } }'];
        yield 'object created by a computed name as an interface of the source' => ['interface Shape {} function make(string $c): Shape { return new $c(); } function e(): array { return ["error" => 1]; }'];
        yield 'closure using the object' => ['function f(Purse $p): \Closure { return function (int $n) use ($p): bool { return $p->n() > $n; }; }'];
        yield 'static factory' => ['final class Purses { public static function one(): Purse { return new Purse(1); } } function f(): int { return Purses::one()->n(); }'];
        yield 'an array holding a class of a similar name' => ['namespace Lib; final class Purse {} function f(Purse $p): array { return [$p, Purse::class]; }'];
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
}
