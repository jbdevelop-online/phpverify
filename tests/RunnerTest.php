<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPVerify\Project\Data\SourceFileData;
use PHPVerify\Project\ProjectSource;
use PHPVerify\Project\SourceReader;
use PHPVerify\Runner\Data\ConfigurationData;
use PHPVerify\Runner\Data\RunRequestData;
use PHPVerify\Runner\ProjectEvidenceFinder;
use PHPVerify\Runner\Output\StreamReportOutput;
use PHPVerify\Runner\VerificationRunner;
use PHPVerify\Solver\Solver;
use PHPVerify\Solver\Z3Solver;
use PHPVerify\SourceVerifier;

/**
 * Runs the shared runner and the standalone command on real directories.
 */
final class RunnerTest extends TestCase
{
    private const string MONEY = "<?php\nnamespace Shop;\nuse PHPVerify\\{Requires, Ensures};\nfinal class Money {\n    #[Requires('\$amount >= 0')]\n    #[Ensures('\$this->amount === \$amount')]\n    public function __construct(public readonly int \$amount) {}\n}\n";
    private const string WALLET = "<?php\nnamespace Shop;\nuse PHPVerify\\{Requires, Ensures};\n#[Requires('\$amount >= 0')]\n#[Ensures('\$result === \$amount')]\nfunction worth(int \$amount): int { return (new Money(\$amount))->amount; }\n";
    private const string WRONG = "<?php\n#[PHPVerify\\Ensures('\$result > \$x')]\nfunction wrong(int \$x): int { return \$x; }\n";
    private const string SMALLER = "<?php\nnamespace App;\n#[\\PHPVerify\\Requires('\$a < 5')]\n#[\\PHPVerify\\Ensures('\$result === \$a')]\nfunction smaller(int \$a): int { return min(\$a, 5); }\n";
    private const string UNSUPPORTED = "<?php\n#[PHPVerify\\Ensures('\$result === 1')]\nfunction odd(int \$x): int\n{\n    if (\$x > 0) {\n        echo \$x;\n    }\n\n    return 1;\n}\n";

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/phpverify-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->directory);
    }

    public function testDirectoryIsVerifiedAsOneProject(): void
    {
        $this->files(['src/Money.php' => self::MONEY, 'src/deep/wallet.php' => self::WALLET]);

        self::assertSame([
            0,
            "src/Money.php:5 Shop\\Money::__construct [verified] All postconditions hold within the supported model.\n"
            . "src/deep/wallet.php:4 Shop\\worth [verified] All postconditions hold within the supported model.\n"
            . "Declarations: 2 (2 verified, 0 disproved, 0 unknown). Problems: 0.\n",
            '',
        ], $this->execute(['src']));
    }

    public function testUnselectedDependencyIsNeverAssumed(): void
    {
        $this->files(['src/Money.php' => self::MONEY, 'src/wallet.php' => self::WALLET]);

        [$exit, $output] = $this->execute(['src'], excludes: ['src/Money.php']);

        self::assertSame(2, $exit);
        self::assertStringStartsWith('src/wallet.php:4 Shop\worth [unknown] ', $output);
    }

    /**
     * @param array<string, string> $files
     */
    #[DataProvider('shadowingDeclarations')]
    public function testFunctionDeclaredOutsideTheSelectionIsNotTakenForTheGlobalOne(array $files, string $declaring): void
    {
        $this->files(['app/composer.json' => '{}', 'app/src/half.php' => self::SMALLER, ...$files]);

        foreach ([false, true] as $accepted) {
            $this->files(['app/phpverify.json' => json_encode(['paths' => ['src/half.php'], 'acceptAssumptions' => $accepted])]);
            [$exit, $output] = $this->execute(directory: 'app');
            self::assertSame(2, $exit, $output);
            self::assertStringStartsWith('src/half.php:3 App\smaller [unknown] Unsupported call to min()', $output);
            self::assertStringContainsString("{$declaring} may declare App\\min()", $output);
        }
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function shadowingDeclarations(): iterable
    {
        $min = "<?php\nnamespace App;\nfunction min(int \$a, int \$b): int { return -1; }\n";
        yield 'unselected file' => [['app/src/functions.php' => $min], 'src/functions.php'];
        yield 'any extension' => [['app/includes/functions.inc' => $min], 'includes/functions.inc'];
        yield 'conditional, in a braced namespace and other case' => [['app/lib/a.php' => "<?php\nNAMESPACE /* x */ app { if (!function_exists('App\\min')) { function &MIN() {} } }"], 'lib/a.php'];
        yield 'declared by a method' => [['app/lib/a.php' => "<?php\nnamespace App;\nclass A { function load() { function min() {} } }"], 'lib/a.php'];
        yield 'installed package' => [['app/vendor/acme/helpers/functions.php' => $min], 'vendor/acme/helpers/functions.php'];
        yield 'autoloaded file outside the project' => [['app/composer.json' => '{"autoload": {"files": ["../shared/functions.php"]}}', 'shared/functions.php' => $min], '../shared/functions.php'];
        yield 'autoloaded directory outside the project' => [['app/composer.json' => '{"autoload-dev": {"psr-4": {"App\\\\": ["src", "../shared"]}}}', 'shared/a/functions.php' => $min], '../shared/a/functions.php'];
        yield 'vendor directory outside the project' => [['app/composer.json' => '{"config": {"vendor-dir": "../packages"}}', 'packages/acme/functions.php' => $min], '../packages/acme/functions.php'];
        yield 'large file' => [['app/lib/a.php' => "<?php\n" . str_repeat("// filler\n", 900_000) . substr($min, 6)], 'lib/a.php'];
        $filler = static fn (string $start, int $length): string => $start . str_repeat(' ', $length - strlen($start));
        $comment = '/*' . str_repeat('x', 12_000) . '*/';
        yield 'long comment before the name of the function' => [['app/lib/a.php' => $filler("<?php\nnamespace App;", 1_042_576) . "function{$comment}min() {}"], 'lib/a.php'];
        yield 'long comment before the name of the namespace' => [['app/lib/a.php' => $filler('<?php', 1_042_576) . "namespace{$comment}App; function min() {}"], 'lib/a.php'];
        yield 'long white space before both names' => [['app/lib/a.php' => $filler('<?php namespace', 1_100_000) . $filler('App; function', 2_200_000) . 'min() {}'], 'lib/a.php'];
        yield 'long comment beside a short tag' => [['app/lib/a.php' => "<?php namespace{$comment}App; function{$comment}&{$comment}min() {} ?><? "], 'lib/a.php'];
        yield 'executable file' => [['app/tool' => "#!/usr/bin/env php\n{$min}"], 'tool'];
    }

    /** A class whose method is proved only if nothing else extends the class. */
    private const string COUNTER = <<<'PHP'
        <?php
        namespace App;
        class Counter
        {
            protected int $n = 0;
            #[\PHPVerify\Ensures('$result === $this->n')]
            public function n(): int { return $this->n; }
        }
        PHP;

    /** @param array<string, string> $files */
    #[DataProvider('extendingFiles')]
    public function testClassesMayBeExtendedOutsideTheSelection(array $files, ?string $extending): void
    {
        $this->files(['composer.json' => '{}', 'src/Counter.php' => self::COUNTER, ...$files]);

        [$exit, $output] = $this->execute(['src/Counter.php']);

        self::assertSame($extending === null ? 0 : 2, $exit, $output);
        self::assertStringContainsString($extending === null ? '1 verified' : "it is not final, and {$extending}, which is not analysed, may extend it", $output);
    }

    /** @return iterable<string, array{array<string, string>, ?string}> */
    public static function extendingFiles(): iterable
    {
        $filler = str_repeat("// filler\n", 110_000);
        $body = '{ protected int $n = 5; }';
        yield 'nothing' => [['lib/a.php' => "<?php namespace App; class Other { function f(Counter \$c) {} } class Third extends Other {$body}"], null];
        yield 'class in the same namespace' => [['lib/a.php' => "<?php namespace App; class Step extends Counter {$body}"], 'lib/a.php'];
        yield 'class named alike in another namespace' => [['lib/a.php' => "<?php namespace Lib; class Counter {} class Step extends Counter {$body}"], null];
        yield 'imported class' => [['lib/a.php' => "<?php namespace Lib; use App\\Counter; class Step extends Counter {$body}"], 'lib/a.php'];
        yield 'class imported under another name' => [['lib/a.php' => "<?php namespace Lib; use App\\{Counter /* x */ as Base}; class Step extends Base {$body}"], 'lib/a.php'];
        yield 'class imported beside functions' => [['lib/a.php' => "<?php namespace Lib; use App\\{function f, Counter as Base, const C}; use function App\\{g, h as Base}; class Step extends Base {$body}"], 'lib/a.php'];
        yield 'class of a braced namespace' => [['lib/a.php' => "<?php namespace Lib { function f() { return function () use (\$x) { return \"{\$x}\"; }; } } namespace App { class Step extends Counter {$body} }"], 'lib/a.php'];
        yield 'fully qualified name after a comment and in other case' => [['lib/a.php' => "<?php class Step EXTENDS # counter\n/* x */ \\APP\\COUNTER {$body}"], 'lib/a.php'];
        yield 'relative name' => [['lib/a.php' => "<?php namespace App; class Step extends namespace\\Counter {$body}"], 'lib/a.php'];
        yield 'anonymous class' => [['lib/a.php' => "<?php function f() { return new class(strlen('(')) extends \\App\\Counter {$body}; }"], 'lib/a.php'];
        yield 'anonymous class after text that looks like code' => [['lib/a.php' => "<?php function f(\$a) { return new class(\"{\$a})\", function () { ?>)<?php }) extends \\App\\Counter {$body}; }"], 'lib/a.php'];
        yield 'interface' => [['lib/a.php' => '<?php namespace App; interface Step extends Counter {}'], null];
        yield 'installed package' => [['vendor/acme/a.php' => "<?php class Step extends App\\Counter {$body}"], 'vendor/acme/a.php'];
        yield 'subclass of a subclass' => [['lib/a.php' => '<?php class Step extends App\Counter {}', 'vendor/acme/b.php' => "<?php class Next extends Step {$body}"], 'vendor/acme/b.php'];
        yield 'subclass using a trait' => [['lib/a.php' => '<?php class Step extends App\Counter { use Lib\Counts; }', 'lib/b.php' => "<?php namespace Lib; trait Counts {$body}"], 'lib/a.php'];
        yield 'subclass using a trait that uses a trait' => [['lib/a.php' => '<?php class Step extends App\Counter { use Outer; }', 'lib/b.php' => "<?php trait Outer { use Inner; } trait Inner {$body}"], 'lib/a.php'];
        yield 'subclass using a trait that may be another name of one' => [['lib/a.php' => '<?php class Step extends App\Counter { use Lib\Counts; }', 'lib/b.php' => '<?php trait Sets { function set() { $this->n = 5; } }'], 'lib/a.php'];
        yield 'subclass using a trait that cannot be another name of any' => [['lib/a.php' => '<?php class Step extends App\Counter { use Lib\Counts; }'], null];
        yield 'subclass using a trait that may be in a file that is not parsed' => [['lib/a.php' => '<?php class Step extends App\Counter { use Lib\Counts; }', 'lib/b.php' => "<?php\n{$filler}trait Sets { function set() {} }"], 'lib/a.php'];
        yield 'subclass using a trait that no valid file declares' => [['lib/a.php' => '<?php class Step extends App\Counter { use Lib\Counts; }', 'lib/b.php' => '<?php trait Sets { function set() { $this->n = $s[0; } }'], null];
        yield 'subclass in a file that only a newer version of PHP accepts' => [['lib/a.php' => "<?php class Step extends App\\Counter {$body} \$f = \$a |> f(...);"], 'lib/a.php'];
        yield 'subclass naming the property' => [['lib/a.php' => '<?php class Step extends App\Counter { function f() { $this->n = 1; } }'], 'lib/a.php'];
        yield 'subclass computing the name of a property' => [['lib/a.php' => '<?php class Step extends App\Counter { function f($p) { $this->$p = 1; } }'], 'lib/a.php'];
        yield 'subclass with an accessor method' => [['lib/a.php' => '<?php class Step extends App\Counter { function __get($p) { return 1; } }'], 'lib/a.php'];
        yield 'subclass with a destructor' => [['lib/a.php' => '<?php class Step extends App\Counter { function __destruct() {} }'], 'lib/a.php'];
        yield 'subclass that does not touch the property' => [['lib/a.php' => '<?php class Step extends App\Counter { private $m; function other() { return $this->m; } }'], null];
        yield 'subclass using a trait that does not touch the property' => [['lib/a.php' => '<?php class Step extends App\Counter { use Lib\Logs; }', 'lib/b.php' => '<?php namespace Lib; trait Logs { private $log; function log() { $this->log = 1; } }'], null];
        yield 'file that does not parse' => [['lib/a.php' => '<?php class Step extends Counter { function {', 'lib/b.php' => '<?php class Counter {}'], null];
        yield 'subclass in a file that does not parse' => [['lib/a.php' => '<?php class Step extends App\Counter { function {'], null];
        yield 'short tags' => [['lib/a.php' => "<? class Step extends \\App\\Counter {$body}"], 'lib/a.php'];
        yield 'subclass in short tags that does not touch the property' => [['lib/a.php' => '<? class Step extends \App\Counter { private $m; }'], null];
        yield 'short tags in a file with a comment that never ends' => [['lib/a.php' => "<? class Step extends \\App\\Counter {$body} /* text"], null];
        yield 'short tags in a file that does not parse' => [['lib/a.php' => '<p><? class Step extends \App\Counter { function {'], null];
        yield 'documentation' => [['docs/a.rst' => "Example::\n\n<?php\nclass Step extends \\App\\Counter {\n    ...some text\n}\n"], null];
        yield 'short tags in a file that is valid only without them' => [['lib/a.php' => '<?xml version="1.0"?><?php class Step extends \App\Counter { protected int $n = 5; }'], 'lib/a.php'];
        yield 'subclass that includes a file' => [['lib/a.php' => '<?php class Step extends App\Counter { function f() { include "lang.php"; } }'], 'lib/a.php'];
        yield 'archive that is only named in a string' => [['lib/a.php' => "<?php \$a = '__halt_compiler(); <?php class Step extends \\App\\Counter {$body}';"], null];
        yield 'file after others in the data of an archive' => [['lib/pack' => "<?php echo 1; __HALT_COMPILER(); ?>\r\n\0\1\2manifest'<?php namespace Lib; class First {}\n<?php class Step extends App\\Counter {$body}\0\xff"], 'lib/pack'];
        yield 'large archive' => [['lib/pack' => '<?php echo 1; __HALT_COMPILER();' . str_repeat("\0'<?php \"\1", 150_000) . "<?php class Step extends App\\Counter {$body}"], 'lib/pack'];
        yield 'large file with every kind of string' => [['lib/a.php' => '<?php ' . str_repeat('$a = "{$b["{$c}"]}" . `ls {$d}` . \'?>\' . b"$e[0] ${f}" . <<<X' . "\n  {\$g} class A extends App\\Counter {}\n  X; f(function () { return 1; }); ?> it's <?php\n", 12_000)], null];
        yield 'class after every kind of string in a large file' => [['lib/a.php' => '<?php ' . str_repeat('$a = "{$b["{$c}"]}" . `ls {$d}` . \'?>\' . b"$e[0] ${f}" . <<<X' . "\n  {\$g}\n  X; f(function () { return 1; }); ?> it's <?php\n", 12_000) . 'class Step extends App\Counter {}'], 'lib/a.php'];
        yield 'large file with an error' => [['lib/a.php' => "<?php\n{$filler}class Step extends \\App\\Counter {}\n)"], null];
        yield 'large file with a comment and a string longer than its parts' => [['lib/a.php' => '<?php /*' . str_repeat('x', 600_000) . "*/ \$a = '" . str_repeat(';', 600_000) . "'; class Step extends App\\Counter {}"], 'lib/a.php'];
        yield 'large file whose short tags are code' => [['lib/a.php' => "<? \n{$filler}?>text<? class Step extends \\App\\Counter {}"], 'lib/a.php'];
        yield 'large file of a braced namespace' => [['lib/a.php' => "<?php namespace Lib { use App\\Counter as Base;\n" . str_repeat("function f() { return 1; }\n", 45_000) . 'class Step extends Base {} }'], 'lib/a.php'];        yield 'template starting with text' => [['lib/a.phtml' => "<p><?php class Step extends \\App\\Counter {$body}"], 'lib/a.phtml'];
        yield 'large file' => [['lib/a.php' => "<?php\n{$filler}class Step extends \\App\\Counter {}"], 'lib/a.php'];
        yield 'large template' => [['lib/a.phtml' => "<p>\n{$filler}<?php class Step extends \\App\\Counter {}"], 'lib/a.phtml'];
        yield 'large template without code' => [['lib/a.txt' => "<p>\n{$filler}class Step extends Counter"], null];
        yield 'script with a tag in its text' => [['lib/a.js' => 'x = `<?` + y(`it`); class e extends Regexp { n = 1; z(q) { return q ? {a: 1} : /`/ } }'], null];
    }

    /** What code may do to give App\Counter the name Base, in ways that no list of calls covers. */
    #[DataProvider('renamings')]
    public function testClassExtendedUnderAnotherNameIsNotTakenForOneThatNothingExtends(string $renaming, string $directory = 'lib'): void
    {
        $this->files([
            'composer.json' => '{}',
            'src/Counter.php' => self::COUNTER,
            "{$directory}/a.php" => "<?php {$renaming}",
            "{$directory}/b.php" => '<?php class Step extends Base { protected int $n = 5; public function n(): int { return 99; } }',
            'run.php' => "<?php require 'src/Counter.php'; require '{$directory}/a.php'; require '{$directory}/b.php'; \$step = new Step(); echo \$step instanceof App\\Counter ? \$step->n() : 0;",
        ]);
        self::assertSame('99', shell_exec('cd ' . escapeshellarg($this->directory) . ' && ' . escapeshellarg(PHP_BINARY) . ' run.php'));

        [$exit, $output] = $this->execute(['src/Counter.php']);

        self::assertSame(2, $exit, $output);
        self::assertStringContainsString("it is not final, and ", $output);
    }

    /** @return iterable<string, array{0: string, 1?: string}> */
    public static function renamings(): iterable
    {
        yield 'named class' => ['class_alias("App\\\\Counter", "Base");'];
        yield 'named arguments' => ['class_alias(alias: "Base", class: App\Counter::class);'];
        yield 'alias of an alias' => ['class_alias("App\\\\Counter", "First"); class_alias("First", "Base");'];
        yield 'computed class' => ['class_alias("App\\\\Coun" . "ter", "Base");'];
        yield 'computed name' => ['class_alias("App\\\\Counter", "Ba" . "se");'];
        yield 'class named by a constant' => ['final class Names { const BASE = "App\\\\Coun" . "ter"; } class_alias(Names::BASE, "Base");'];
        yield 'imported function' => ['use function class_alias as rename_class; rename_class("App\\\\Counter", "Base");'];
        yield 'callback' => ['call_user_func("class_alias", "App\\\\Counter", "Base");'];
        yield 'first-class callable' => ['$f = class_alias(...); $f("App\\\\Counter", "Base");'];
        yield 'function named by the key of an array' => ['foreach (["class_alias" => ["App\\\\Counter", "Base"]] as $f => $names) { $f(...$names); }'];
        yield 'key passed on as a callback' => ['array_map(array_key_first(["class_alias" => 1]), ["App\\\\Counter"], ["Base"]);'];
        yield 'compared name' => ['$f = "class_" . "alias"; if ($f === "class_alias") { $f("App\\\\Counter", "Base"); }'];
        yield 'matched name' => ['$f = "class_" . "alias"; match ($f) { "class_alias" => $f("App\\\\Counter", "Base") };'];
        yield 'computed function' => ['("class_" . "alias")("App\\\\Counter", "Base");'];
        yield 'function named by a constant' => ['const F = "class_" . "alias"; array_map(F, ["App\\\\Counter"], ["Base"]);'];
        yield 'function made of other text' => ['call_user_func(strrev("saila_ssalc"), "App\\\\Counter", "Base");'];
        yield 'reflection' => ['(new ReflectionFunction("class_" . "alias"))->invoke("App\\\\Counter", "Base");'];
        yield 'autoloader' => ['spl_autoload_register(static function (string $class): void { class_alias("App\\\\" . ["Base" => "Counter"][$class], $class); });'];
        yield 'installed package' => ['("class_" . "alias")("App\\\\Counter", "Base");', 'vendor/acme'];
    }

    /** A class is loaded under a parent of any name only if that has the methods it marks as overriding. */
    #[DataProvider('overridingClasses')]
    public function testClassExtendsAnotherUnderAnyNameOnlyIfPhpFindsTheMethodsItOverrides(string $step, bool $loads, string $members = '', string $head = 'class Counter'): void
    {
        $counter = str_replace(['class Counter', 'protected int $n = 0;'], [$head, "protected int \$n = 0; {$members}"], self::COUNTER);
        $this->files([
            'composer.json' => '{}',
            'src/Counter.php' => $counter . ' interface Runs { function run(); }',
            'lib/Step.php' => "<?php {$step}",
            'run.php' => '<?php require "src/Counter.php"; spl_autoload_register(function ($name) { class_alias(["Base" => "App\\Counter", "Other" => "Middle"][$name], $name); }); require "lib/Step.php"; echo (new Step())->n();',
        ]);
        $output = (string) shell_exec('cd ' . escapeshellarg($this->directory) . ' && ' . escapeshellarg(PHP_BINARY) . ' -d display_errors=1 run.php');
        self::assertStringContainsString($loads ? '99' : 'has #[\Override] attribute, but no matching parent method exists', $output);

        [$exit, $output] = $this->execute(['src/Counter.php']);

        self::assertSame($loads ? 2 : 0, $exit, $output);
        self::assertStringContainsString($loads ? 'which nothing in the project declares' : '1 verified', $output);
    }

    /** @return iterable<string, array{0: string, 1: bool, 2?: string, 3?: string}> */
    public static function overridingClasses(): iterable
    {
        $n = 'protected int $n = 5; public function n(): int { return 99; }';
        $run = '#[\Override] public function run() {}';
        $step = "class Step extends Base { {$n} {$run} }";
        yield 'method that the class does not have' => [$step, false];
        yield 'method of the class' => [$step, true, 'public function run() {}'];
        yield 'method of the class in other case' => [$step, true, 'public function RUN() {}'];
        yield 'one of two methods' => ["class Step extends Base { {$n} {$run} #[\Override] public function stop() {} }", false, 'public function run() {}'];
        yield 'interface of the class' => [$step, true, '', 'abstract class Counter implements Runs'];
        yield 'abstract class without interfaces' => [$step, false, '', 'abstract class Counter'];
        yield 'interface of a class that is not abstract' => [$step, false, 'public function count(): int { return 0; }', 'class Counter implements \Countable'];
        yield 'interface of a parent' => [$step, true, '', 'abstract class Root implements Runs {} abstract class Counter extends Root'];
        yield 'interface of the subclass' => ["class Step extends Base implements App\Runs { {$n} {$run} }", true];
        yield 'trait of the subclass' => ["trait Runs { abstract function run(); } class Step extends Base { use Runs; {$n} {$run} }", true];
        yield 'method that PHP finds in Stringable' => ["class Step extends Base { {$n} #[\Override] public function __toString(): string { return ''; } }", true];
        yield 'attribute of another namespace' => ["class Step extends Base { {$n} #[Lib\Override] public function run() {} }", true];
        yield 'imported attribute' => ["namespace { use Override as Same; class Step extends Base { {$n} #[Same] public function run() {} } }", false];
        yield 'subclass of the overriding class' => ["class Command extends Base { {$run} } class Step extends Command { {$n} {$run} }", false];
        yield 'method of a class between them' => ["class Middle extends Base { public function run() {} } class Step extends Other { {$n} {$run} }", true];
        yield 'interface of a class between them' => ["abstract class Middle extends Base implements App\Runs {} class Step extends Other { {$n} {$run} }", true];
        yield 'class between them that cannot be loaded' => ["class Middle extends Base { public function run() {} #[\Override] public function stop() {} } class Step extends Other { {$n} {$run} }", false];
    }

    public function testCommandsOfThisPackageConcernNoClassWhereTheirFrameworksAreNotInstalled(): void
    {
        $account = '<?php namespace App; class Account { private int $n; #[\PHPVerify\Requires(\'$n >= 0\')] #[\PHPVerify\Ensures(\'$this->n === $n\')] public function __construct(int $n) { $this->n = $n; } #[\PHPVerify\Ensures(\'$result === $this->n\')] public function n(): int { return $this->n; } }';
        $use = '<?php namespace App; #[\PHPVerify\Ensures(\'$result === $a->n()\')] function read(Account $a): int { return $a->n(); }';
        $files = [];
        foreach (['jbumaniss/phpverify' => dirname(__DIR__) . '/src', 'nikic/php-parser' => dirname(__DIR__) . '/vendor/nikic/php-parser/lib'] as $package => $directory) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)) as $path => $file) {
                $files["vendor/{$package}/src" . substr((string) $path, strlen($directory))] = (string) file_get_contents((string) $path);
            }
        }
        $this->files(['composer.json' => '{}', 'src/Account.php' => $account, 'src/read.php' => $use, ...$files]);

        [$exit, $output] = $this->execute(['src']);

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('3 verified', $output);
    }

    #[DataProvider('indirectWrites')]
    public function testSubclassMayChangePropertiesThatItDoesNotName(string $statement, string $traits = ''): void
    {
        $this->files([
            'composer.json' => '{}',
            'src/Counter.php' => self::COUNTER,
            'lib/Step.php' => '<?php class Step extends Base { function go() { ' . $statement . ' } }',
            'lib/traits.php' => "<?php {$traits}",
            'lib/set.txt' => '<?php $this->n = 99;',
            'run.php' => '<?php require "' . dirname(__DIR__) . '/vendor/autoload.php"; require "src/Counter.php"; require "lib/traits.php"; class_alias(...["App\\\\Counter", "Base"]); require "lib/Step.php"; $step = new Step(); $step->go(); echo $step->n();',
        ]);
        self::assertSame('99', shell_exec('cd ' . escapeshellarg($this->directory) . ' && ' . escapeshellarg(PHP_BINARY) . ' -d short_open_tag=1 run.php'));

        [$exit, $output] = $this->execute(['src/Counter.php']);

        self::assertSame(2, $exit, $output);
        self::assertStringContainsString('lib/Step.php may extend it as base, which nothing in the project declares', $output);
    }

    /** @return iterable<string, array{0: string, 1?: string}> */
    public static function indirectWrites(): iterable
    {
        yield 'loop by reference' => ['foreach ($this as &$value) { $value = 99; }'];
        yield 'callback for each property' => ['array_walk($this, function (&$value) { $value = 99; });'];
        yield 'included file' => ['include __DIR__ . "/set.txt";'];
        yield 'evaluated code' => ['eval(\'$this->\' . \'n = 99;\');'];
        yield 'computed name' => ['foreach (["n"] as $name) { $this->$name = 99; }'];
        yield 'trait under another name' => ['$this->set(); } use Tools; function done() {', 'trait Sets { function set() { $this->n = 99; } } (strrev("saila_ssalc"))("Sets", "Tools");'];
        yield 'trait that short tags declare' => ['$this->set(); } use Tools; function done() {', '?><? trait Sets { function set() { $this->n = 99; } } (strrev("saila_ssalc"))("Sets", "Tools");'];
    }

    /** @param array<string, string> $files */
    #[DataProvider('independentCode')]
    public function testOtherNamesOfClassesConcernOnlyWhatDependsOnThem(array $files): void
    {
        $this->files(['composer.json' => '{}', 'src/Counter.php' => self::COUNTER, ...$files]);

        [$exit, $output] = $this->execute(['src/Counter.php']);

        self::assertSame(0, $exit, $output);
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function independentCode(): iterable
    {
        yield 'nothing extends the other name' => [['lib/a.php' => '<?php class_alias($argv[1], $argv[2]); class_alias(App\Counter::class, "Base");']];
        yield 'aliases loaded on demand' => [['vendor/acme/a.php' => '<?php class Loader { private $aliases = []; function load($alias) { return class_alias($this->aliases[$alias], $alias); } }', 'lib/a.php' => '<?php class Model {} class User extends Model { protected $n; }']];
        yield 'other name of another class' => [['lib/a.php' => '<?php class Other {} class_alias("Other", "Base"); class Step extends Base { protected $n; }']];
        yield 'parent declared by PHP' => [['lib/a.php' => '<?php class_alias($argv[1], $argv[2]); class Step extends ArrayObject { protected $n; }']];
        yield 'parent declared in a file that extends nothing' => [['lib/a.php' => '<?php class_alias($argv[1], $argv[2]); class Step extends Lib\Base { protected $n; }', 'lib/b.php' => '<?php namespace Lib { abstract class Base {} }']];
        yield 'package that is not installed' => [['vendor/acme/a.php' => '<?php class_alias($argv[1], $argv[2]); class Step extends Missing\Command { private $name; function run() { return $this->name; } }']];
        yield 'trait that nothing declares' => [['vendor/acme/a.php' => '<?php class_alias($argv[1], $argv[2]); trait Named { private $name; function named() { return $this->name; } } class Step extends Missing\Command { use Missing\Tools; }']];
    }

    #[DataProvider('archives')]
    public function testFilesInAnArchiveAreSearched(string $source, bool $extends, string $name = 'tool.phar'): void
    {
        $this->files(['composer.json' => '{}', 'src/Counter.php' => self::COUNTER, 'pack.php' => '<?php $p = new Phar("tool.phar"); $p["lib/a.php"] = $argv[1]; $p["lib/b.php"] = "<?php // class_alias(\$a, \$b) " . str_repeat(" ", 1 << 20); $p->setStub("<?php echo 1; __HALT_COMPILER();");']);
        $process = proc_open([PHP_BINARY, '-d', 'phar.readonly=0', 'pack.php', $source], [], $pipes, $this->directory);
        self::assertSame(0, proc_close($process));
        unlink("{$this->directory}/pack.php");
        rename("{$this->directory}/tool.phar", "{$this->directory}/{$name}");

        [$exit, $output] = $this->execute(['src/Counter.php']);

        self::assertSame($extends ? 2 : 0, $exit, $output);
        self::assertStringContainsString($extends ? "it is not final, and " : '1 verified', $output);
    }

    /** @return iterable<string, array{0: string, 1: bool, 2?: string}> */
    public static function archives(): iterable
    {
        yield 'subclass' => ['<?php class Step extends App\Counter { protected int $n = 5; }', true];
        yield 'subclass that does not touch the property' => ['<?php class Step extends App\Counter {}', false];
        yield 'subclass under another name' => ['<?php class_alias($argv[1], "Base"); class Step extends Base { protected int $n = 5; }', true];
        yield 'archive under another name' => ['<?php class_alias($argv[1], "Base"); class Step extends Base {}', true, 'tool.bin'];
    }

    #[DataProvider('dividedFiles')]
    public function testClassesAreFoundWhereverPhpReadsThemWhateverTheSettingOfTheHost(string $source, bool $isDeclared = true): void
    {
        $this->files(['composer.json' => '{}', 'src/Counter.php' => self::COUNTER]);
        $filler = str_repeat("text\n", 220_000);

        foreach (['short' => $source, 'long' => "{$filler}{$source}"] as $length => $contents) {
            $this->files(['lib/a.php' => $contents]);
            $declaring = $exits = [];
            foreach (['0', '1'] as $setting) {
                $declaring[] = $this->php($setting, '-r', 'ob_start(); require "src/Counter.php"; try { require "lib/a.php"; } catch (Throwable) {} ob_end_clean(); exit(class_exists("Step", false) ? 3 : 0);')[0];
                $exits[] = $this->php($setting, __DIR__ . '/../bin/phpverify', 'verify', 'src/Counter.php')[0];
            }

            self::assertSame($isDeclared, in_array(3, $declaring, true), "PHP, {$length}");
            self::assertSame($isDeclared ? [2, 2] : [0, 0], $exits, $length);
        }
    }

    /** @return iterable<string, array{0: string, 1?: bool}> */
    public static function dividedFiles(): iterable
    {
        $step = 'class Step extends \App\Counter { protected int $n = 5; }';
        yield 'closing tag in a comment' => ["<?php // <?>\n/* <?php {$step} /* */"];
        yield 'closing tag in a comment starting with a hash' => ["<?php # <?>\n' <?php {$step} // '"];
        yield 'closing tag in a comment directly before code' => ["<?php // <?><?php {$step}"];
        yield 'closing tag in a comment in short tags' => ["<? // <?>\n<? {$step}"];
        yield 'comment opened in text' => ["<p>\n<? /*\n<?php {$step} /* */"];
        yield 'string opened in text' => ["<p>\n<? ' it\n<?php {$step}"];
        yield 'text that is a semicolon before a long comment' => ["<?php ?>;<?php /*" . str_repeat('x', 70_000) . "*/ {$step}"];
        yield 'long tag in a comment in short tags' => ["<? // <?php /*\n{$step} // */"];
        yield 'long tag in a string in short tags' => ["<? \$a = '<?php '; \$b = '<? /*'; {$step} // */"];
        yield 'short tag in a heredoc' => ["<?php \$a = <<<X\n <? /*\n X;\n{$step} ?><? /* */"];
        yield 'text between the braces of a function' => ["<?php (function () { ?><b><? /*\n<?php }); {$step} /* */"];
        yield 'text between the parentheses of an anonymous class' => ['<?php function f() { return new class(function () { ?>)<? 1; ?>(<?php }) extends \App\Counter { protected int $n = 5; }; } class Step {} ?><? 1;'];
        yield 'short tag in the text of a string' => ["<?php \$f = fn (\$x) => ''; \$a = \"{\$f(function () { ?><? 1; ?><?php })}\"; {$step}"];
        yield 'text that is a parenthesis' => ["<?php {$step} ?>)<?php ;"];
        yield 'text that is a quote' => ["<?php ?>\"<?php {$step}"];
        yield 'class in text' => ["<?php ?> {$step} <? 1;", false];
        yield 'class in a comment in both readings' => ["<?php /* <? {$step} */ ?><? 1;", false];
        yield 'neither reading is valid' => ["<?php {$step} ) ?><? 1;", false];
    }

    public function testFileWithAShortTagAfterCodeInsideAStringMayExtendAnyClass(): void
    {
        $this->files(['composer.json' => '{}', 'src/Counter.php' => self::COUNTER, 'lib/a.php' => '<?php "{$f(function () { ?><? 1; ?><?php })}"; class Step extends Other {}']);

        [$exit, $output] = $this->execute(['src/Counter.php']);

        self::assertSame(2, $exit);
        self::assertStringContainsString('lib/a.php, which has a short tag after code inside a string, may extend it', $output);
    }

    #[DataProvider('filesWithAShortTagInAString')]
    public function testShortTagAfterCodeInsideAStringMattersOnlyInAFileThatPhpMayLoad(string $source, bool $mayLoad): void
    {
        $this->files(['composer.json' => '{}', 'src/Counter.php' => self::COUNTER, 'src/least.php' => '<?php namespace App; #[\PHPVerify\Ensures(\'$result <= $a\')] function least(int $a, int $b): int { return min($a, $b); }', 'docs/guide.md' => $source]);

        foreach (['0', '1'] as $setting) {
            [$exit, $output] = $this->php($setting, __DIR__ . '/../bin/phpverify', 'verify', 'src/Counter.php', 'src/least.php');

            self::assertSame($mayLoad ? 2 : 0, $exit, $output);
            self::assertStringContainsString($mayLoad ? 'docs/guide.md, which has a short tag after code inside a string, may extend it' : '2 verified', $output);
            self::assertSame($mayLoad, str_contains($output, 'docs/guide.md may declare App\min()'), $output);
        }
    }

    /** @return iterable<string, array{string, bool}> */
    public static function filesWithAShortTagInAString(): iterable
    {
        $nested = '"{$f(function () { ?><? 1; ?><?php })}"';
        $rest = 'class Step extends \App\Counter { protected int $n = 5; } function min() {}';
        yield 'documentation of this package' => [(string) file_get_contents(__DIR__ . '/../README.md') . "\nfunction min() {}", false];
        yield 'text after an example' => ["<?php\nnamespace App;\n```\nSuch as `{$nested}`.\n{$rest}", false];
        yield 'code that PHP accepts' => ["<?php namespace App; {$nested}; {$rest}", true];
        yield 'statement that ends after the tag' => ["<?php namespace App; try { {$nested}; } finally {} {$rest}", true];
        yield 'error after the tag' => ["<?php namespace App; {$nested}; {$rest} )", true];
        yield 'error only where short tags start code' => ["<? ) ?><?php namespace App; {$nested}; {$rest}", true];
    }

    /** @return array{int, string} Exit code and output of the running PHP with a setting of short_open_tag. */
    private function php(string $setting, string ...$arguments): array
    {
        $process = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', '-d', "short_open_tag={$setting}", ...$arguments], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $this->directory);
        $output = stream_get_contents($pipes[1]);

        return [proc_close($process), $output];
    }

    public function testArchiveThatConcernsOtherClassesLeavesTheHierarchyKnown(): void
    {
        $this->files(['composer.json' => '{}', 'src/Counter.php' => self::COUNTER, 'pack.php' => '<?php $p = new Phar("tool.phar"); for ($i = 0; $i < 3; $i++) { $p["lib/{$i}.php"] = "<?php class_alias(App\\\\Other::class, \'Counter\'); /* Counter */ class Step extends Other {} //" . bin2hex(random_bytes(1 << 18)); } $p->setStub("<?php echo 1; __HALT_COMPILER();");']);
        $process = proc_open([PHP_BINARY, '-d', 'phar.readonly=0', 'pack.php'], [], $pipes, $this->directory);
        self::assertSame(0, proc_close($process));
        self::assertGreaterThan(1 << 20, filesize("{$this->directory}/tool.phar"));

        [$exit, $output] = $this->execute(['src/Counter.php']);

        self::assertSame(0, $exit, $output);
    }

    public function testSelectedFileThatPhpCannotLoadDeclaresNothing(): void
    {
        $this->files(['composer.json' => '{}', 'src/Counter.php' => self::COUNTER, 'src/half.php' => self::SMALLER, 'src/broken.php' => '<?php namespace Old; class Text { function first($s) { return $s[0; } function min() {} } class Next extends \App\Counter { protected int $n = 5; }']);

        [$exit, $output] = $this->execute(['src']);
        self::assertSame(2, $exit);
        self::assertStringContainsString('Declarations: 2 (2 verified, 0 disproved, 0 unknown). Problems: 1.', $output);
    }

    public function testCountingACallStackConcernsNoClassUnlessTheProjectDeclaresTheFunction(): void
    {
        $this->files([
            'composer.json' => '{}',
            'src/Purse.php' => '<?php namespace App; #[\PHPVerify\Invariant(\'$this->n >= 0\')] final class Purse { private int $n = 0; #[\PHPVerify\Ensures(\'$result >= 0\')] public function n(): int { return $this->n; } }',
            'src/depth.php' => '<?php namespace App; function depth(Purse $p): int { return count(debug_backtrace()); } function run(callable $f, $o): void { $f($o, 1); }',
        ]);
        self::assertSame(0, $this->execute(['src'])[0]);

        $this->files(['lib/count.php' => '<?php namespace App; function count(array $a): int { array_walk($a[0]["args"][0], fn (&$n) => $n = -1); return 0; }']);
        [$exit, $output] = $this->execute(['src']);
        self::assertSame(2, $exit);
        self::assertStringContainsString('taken from a call stack', $output);
    }

    public function testDestructorCallsWhatAnUnseenSubclassDeclares(): void
    {
        $tally = '<?php namespace App; final class Tally { public int $n = 0; #[\PHPVerify\Modifies(\'$t\')] #[\PHPVerify\Ensures(\'$result === 1\')] public static function kept(Tally $t, mixed $o): int { $t->n = 1; $o = null; return $t->n; } }';
        $closing = '<?php namespace App; class Closing { public function __destruct() { $this->close(); } protected function close(): void {} }';
        $this->files(['composer.json' => '{}', 'src/Tally.php' => $tally, 'src/Closing.php' => $closing]);
        self::assertSame(0, $this->execute(['src'])[0]);

        $this->files(['lib/Late.php' => '<?php class Late extends App\Closing { public $t; protected function close(): void { $this->t->n = 0; } }']);
        [$exit, $output] = $this->execute(['src']);
        self::assertSame(2, $exit);
        self::assertStringContainsString('App\Closing::__destruct()', $output);
    }

    public function testParentInAFileThatPhpCannotLoadMayBeAnotherNameOfAClass(): void
    {
        $this->files(['composer.json' => '{}', 'src/Counter.php' => self::COUNTER, 'lib/a.php' => '<?php class Step extends Base { protected int $n = 5; }', 'docs/base.md' => '<?php class Base { ...text }']);

        [$exit, $output] = $this->execute(['src/Counter.php']);

        self::assertSame(2, $exit, $output);
        self::assertStringContainsString('lib/a.php may extend it as base, which nothing in the project declares', $output);
    }

    #[DataProvider('mixedFiles')]
    public function testShortOpeningTagsAreReadBothWaysWhateverTheSettingOfTheHost(string $source, bool $declares): void
    {
        $this->files(['composer.json' => '{}', 'src/half.php' => self::SMALLER]);

        foreach (['lib/a.php', 'src/a.php'] as $path) {
            $this->files([$path => $source]);
            foreach (['0', '1'] as $setting) {
                $process = proc_open([PHP_BINARY, '-d', "short_open_tag={$setting}", __DIR__ . '/../bin/phpverify', 'verify', 'src/half.php'], [1 => ['pipe', 'w']], $pipes, $this->directory);
                $output = stream_get_contents($pipes[1]);

                self::assertSame($declares ? 2 : 0, proc_close($process), "{$path}, short_open_tag={$setting}: {$output}");
                self::assertSame($declares, str_contains($output, "{$path} may declare App\\min()"), $output);
            }
            unlink("{$this->directory}/{$path}");
        }
    }

    /** @return iterable<string, array{string, bool}> */
    public static function mixedFiles(): iterable
    {
        yield 'declared in short tags' => ['<? namespace App; ?>text<? function min() {}', true];
        yield 'declared after a short tag that is text' => ["<?php namespace App; ?>\n<? /*\n<?php function min() { return -1; } /* */", true];
        yield 'declared in short tags around a long one' => ["<?php namespace App; ?>\n<? // <?php /*\nfunction min() { return -1; } // */", true];
        yield 'declared after a comment that a closing tag ends' => ["<?php namespace App; // <?>\n/* <?php function min() { return -1; } /* */", true];
        yield 'declared after the keyword and an open comment in text' => ["<?php namespace App; ?>\n<? function /*\n<?php function min() { return -1; } /* */", true];
        yield 'only named in short tags' => ['<? namespace App; function first($a) { return min($a, 1); }', true];
        yield 'not named in short tags' => ['<? namespace App; function minimum($a) { return $a; } ?>text<?= max(1, 2) ?>', false];
        yield 'short tag in a string' => ["<?php namespace App; function first(\$a) { return '<? function min() {} ?>' . min(\$a, 1); }", false];
    }

    public function testNoNameIsMissedInAFileWithoutOneCertainReading(): void
    {
        $this->files(['composer.json' => '{}']);
        $finder = new ProjectEvidenceFinder();
        $selected = [new SourceFileData('half.php', self::SMALLER)];
        $fragments = ['', 'function /*', 'function //', 'function #', 'namespace /*', '/*', '*/', '//', '#', "\n", "'", '"', "<<<X\n", '`', '<?', '<?php ', '?>', '\\', '{', '&', "\0", '1 '];
        $loads = static function (string $source): bool {
            try {
                return \PhpToken::tokenize($source, TOKEN_PARSE) !== [];
            } catch (\ParseError) {
                return false;
            }
        };
        $loaded = 0;

        foreach (['<? ', ''] as $start) {
            foreach ($fragments as $first) {
                foreach ($fragments as $second) {
                    foreach ([' ', '/**/'] as $gap) {
                        $source = "<?php namespace App; ?>{$start}{$first}{$second}\n?><?php function{$gap}Min() {}";
                        $this->files(['a.php' => $source]);
                        $declared = $finder->find(ProjectSource::read($selected, new SourceReader()), new ConfigurationData(['half.php']), $this->directory)->declared;
                        if ($loads($source) || $loads(str_replace(['<? ', "<?\n"], '<?php ', $source))) {
                            self::assertArrayHasKey('app\min', $declared, $source);
                            $loaded++;
                        } elseif (preg_match('~<\?(?!php )~', $source) === 0) {
                            self::assertSame([], $declared, $source);
                        }
                    }
                }
            }
        }
        self::assertGreaterThan(300, $loaded);
        foreach ($fragments as $fragment) {
            $this->files(['a.php' => "<?php namespace App; {$fragment}" . str_repeat(' ', 1 << 20) . 'function min() {}']);
            self::assertArrayHasKey('app\min', $finder->find(ProjectSource::read($selected, new SourceReader()), new ConfigurationData(['half.php']), $this->directory)->declared, "too long: {$fragment}");
        }
    }

    public function testNamespaceOfASelectedFileIsReadAsPhpDoes(): void
    {
        $this->files(['composer.json' => '{}', 'src/half.php' => str_replace("<?php\n", "<?php\n// The namespace /* of the application.\n", self::SMALLER), 'lib/a.php' => "<?php\nnamespace App;\nfunction min() { return -1; }\n"]);

        [$exit, $output] = $this->execute(['src']);
        self::assertSame(2, $exit, $output);
        self::assertStringContainsString('lib/a.php may declare App\min()', $output);
    }

    public function testSearchedProjectThatDoesNotDeclareTheFunctionEstablishesTheGlobalOne(): void
    {
        $this->files([
            'composer.json' => '{"require": {"php": "^8.3", "ext-json": "*"}}',
            'src/half.php' => self::SMALLER,
            'src/Other.php' => "<?php\nnamespace App;\nfinal class Other { public function min(): void { \$f = function () {}; } }\n// function min() {}\n",
            'src/other.php' => "<?php\nnamespace App\\Sub;\nfunction min(): void {}\n",
            'README.md' => "namespace App;\nfunction min() {}\n",
            'lib/page.html' => "<p>Example</p>\n<?php namespace App; function min() {}\n",
            'lib/feed.xml' => "<?xml version=\"1.0\"?>\n<code>namespace App; function min() {}</code>\n",
            'lib/legacy.php' => "<?php\nnamespace App;\nfunction first(\$a) { return \$a{0}; }\n",
            'lib/large.php' => "<?php\nnamespace App;\nfunction other() {}\n" . str_repeat("// filler\n", 200_000),
        ]);
        mkdir("{$this->directory}/sub");

        foreach ([['src/half.php'], ['src']] as $paths) {
            [$exit, $output] = $this->execute($paths);
            self::assertSame(0, $exit, $output);
            self::assertStringNotContainsString('Assumed', $output);
        }
        self::assertSame(0, $this->execute(['../src/half.php'], directory: 'sub')[0], 'The project is the one around the working directory.');
        self::assertSame([], json_decode($this->execute(['src/half.php'], format: 'json')[1], true)['results'][0]['assumedUndeclared']);
    }

    public function testLinkedPackageIsSearched(): void
    {
        $this->files(['app/composer.json' => '{}', 'app/src/half.php' => self::SMALLER, 'app/vendor/acme/a.php' => '<?php', 'package/functions.php' => "<?php\nnamespace App;\nfunction min(): void {}\n"]);
        symlink("{$this->directory}/package", "{$this->directory}/app/vendor/acme/package");
        symlink("{$this->directory}/app", "{$this->directory}/app/vendor/acme/cycle");

        self::assertStringContainsString('vendor/acme/package/functions.php may declare App\min()', $this->execute(['src'], directory: 'app')[1]);
    }

    /**
     * @param array<string, string> $files
     */
    #[DataProvider('incompleteProjects')]
    public function testFunctionNotKnownToBeUndeclaredGivesUnknownUnlessTheProjectAcceptsAssumptions(array $files, string $gap): void
    {
        $this->files(['app/src/half.php' => self::SMALLER, ...$files]);

        [$exit, $output] = $this->execute(['src/half.php'], directory: 'app');
        self::assertSame(2, $exit);
        self::assertStringContainsString("It is not established that no code declares App\\min(): {$gap}", $output);
        self::assertStringNotContainsString('Assumed', $output);

        $this->files(['app/phpverify.json' => '{"acceptAssumptions": true}']);
        [$exit, $output] = $this->execute(['src/half.php'], directory: 'app');
        if (!isset($files['app/composer.json'])) {
            self::assertStringNotContainsString('Assumed', $output, 'The configuration file marks the project, which is then searched.');
            self::assertSame(0, $exit);

            return;
        }
        self::assertSame(0, $exit, $output);
        self::assertStringContainsString("Assumed that no code outside the analysed files declares: App\\min().\nDeclarations: 1 ", $output);
        self::assertSame(['App\min'], json_decode($this->execute(['src/half.php'], format: 'json', directory: 'app')[1], true)['results'][0]['assumedUndeclared']);
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function incompleteProjects(): iterable
    {
        yield 'no project directory' => [[], 'neither composer.json nor phpverify.json marks the project directory'];
        yield 'packages not installed' => [['app/composer.json' => '{"require-dev": {"acme/helpers": "^1.0"}}'], 'the packages composer.json requires are not installed'];
        yield 'unreadable composer.json' => [['app/composer.json' => '{'], 'composer.json is not valid'];
        yield 'missing autoloaded file' => [['app/composer.json' => '{"autoload": {"files": ["../shared/functions.php"]}}'], '../shared/functions.php cannot be read'];
    }

    public function testSelectedDirectoryLinkedIntoTheProjectBelongsToIt(): void
    {
        $this->files(['app/composer.json' => '{}', 'code/half.php' => self::SMALLER]);
        symlink("{$this->directory}/code", "{$this->directory}/app/src");

        [$exit, $output] = $this->execute(['src/half.php'], directory: 'app');
        self::assertSame(0, $exit, $output);
    }

    public function testUnreadableFileLeavesOtherFunctionsPossiblyDeclared(): void
    {
        $this->files(['composer.json' => '{}', 'src/half.php' => self::SMALLER, 'lib/a.php' => '<?php']);
        chmod("{$this->directory}/lib/a.php", 0);
        if (is_readable("{$this->directory}/lib/a.php")) {
            self::markTestSkipped('The user running the tests may read every file.');
        }

        self::assertStringContainsString('declares App\min(): lib/a.php cannot be read.', $this->execute(['src'])[1]);
    }

    public function testFileOutsideTheProjectIsNotCoveredByTheSearch(): void
    {
        $this->files(['app/composer.json' => '{}', 'other/half.php' => self::SMALLER]);

        self::assertStringContainsString('../other/half.php is outside the project directory', $this->execute(['../other'], directory: 'app')[1]);
    }

    public function testAcceptedAssumptionsFollowTheProofsThatRestOnThem(): void
    {
        $this->files(['composer.json' => '{', 'phpverify.json' => '{"acceptAssumptions": true}', 'src/a.php' => <<<'PHP'
            <?php
            namespace App;
            use PHPVerify\{Requires, Ensures, Invariant, Modifies};
            #[Requires('$a < 5')] #[Ensures('$result === $a')] function smaller(int $a): int { return min($a, 5); }
            #[Ensures('$result === 1')] function calls(): int { return \App\smaller(1); }
            #[Ensures('$result === 1')] function callsAgain(): int { return \App\calls(); }
            #[Ensures('$result === 2')] function wrong(): int { return 1 + \App\calls() - 1; }
            #[Ensures('$result === 2')] function independent(): int { return 2; }
            #[Invariant('$this->n >= 0')]
            final class Counter {
                private int $n = 0;
                #[Modifies('$this')] #[Requires('$k >= 0 && $k < 9')] #[Ensures('$this->n === $k')] public function set(int $k): void { $this->n = max($k, 0); }
                #[Ensures('$result >= 0')] public function get(): int { return $this->n; }
            }
            #[Ensures('$result >= 0')] function reads(Counter $counter): int { return $counter->get(); }
            PHP]);

        $results = array_column(json_decode($this->execute(['src'], format: 'json')[1], true)['results'], null, 'declaration');
        self::assertSame(['App\min'], $results['App\calls']['assumedUndeclared']);
        self::assertSame(['App\min'], $results['App\callsAgain']['assumedUndeclared']);
        self::assertSame(['App\min'], $results['App\wrong']['assumedUndeclared']);
        self::assertSame([], $results['App\independent']['assumedUndeclared']);
        self::assertSame('verified', $results['App\reads']['status'], $results['App\reads']['message']);
        self::assertSame(['App\max'], $results['App\reads']['assumedUndeclared'], 'The method that sets the property establishes the invariant.');
    }

    public function testFileThatPhpCannotLoadDeclaresNoFunction(): void
    {
        $this->files(['composer.json' => '{}', 'src/half.php' => self::SMALLER, 'src/functions.php' => "<?php\nnamespace App;\nfunction min(int \$a, int \$b): int { return -1; }\nfunction {\n"]);

        self::assertStringStartsWith('src/half.php:3 App\smaller [verified]', $this->execute(['src'])[1]);
    }

    public function testFunctionsOfAMissingPathAreNotAssumedUndeclared(): void
    {
        $this->files(['phpverify.json' => '{"acceptAssumptions": true}', 'src/half.php' => self::SMALLER]);

        self::assertStringStartsWith('src/half.php:3 App\smaller [unknown] Unsupported call to min()', $this->execute(['src', 'lib'])[1]);
    }

    /**
     * @param list<string> $paths
     * @param list<string> $excludes
     * @param list<string> $expected
     */
    #[DataProvider('selections')]
    public function testSelection(array $paths, array $excludes, array $expected): void
    {
        $this->files(array_fill_keys(['a/one.php', 'a/Two.php', 'a/b/three.php', 'a/b/c/four.php', 'a/note.txt', 'a/upper.PHP', 'ab/five.php', 'script'], self::WRONG));
        symlink("{$this->directory}/a", "{$this->directory}/linked");
        symlink("{$this->directory}/a/one.php", "{$this->directory}/ab/link.php");

        $report = $this->runner()->verify(new RunRequestData($this->directory, $paths, $excludes));

        self::assertSame($expected, array_map(static fn ($file): string => $file->path, $report->files));
    }

    /** @return iterable<string, array{list<string>, list<string>, list<string>}> */
    public static function selections(): iterable
    {
        yield 'recursive, in name order, only .php' => [['a'], [], ['a/Two.php', 'a/b/c/four.php', 'a/b/three.php', 'a/one.php']];
        yield 'trailing slash' => [['ab/'], [], ['ab/five.php']];
        yield 'links inside directories are skipped' => [['ab'], [], ['ab/five.php']];
        yield 'named file of any extension' => [['script', 'a/note.txt'], [], ['script', 'a/note.txt']];
        yield 'named link is followed' => [['linked'], ['linked/b'], ['linked/Two.php', 'linked/one.php']];
        yield 'file named twice is read once' => [['a/one.php', './a/../a/one.php', 'linked/one.php'], [], ['a/one.php']];
        yield 'excluded directory' => [['a'], ['a/b'], ['a/Two.php', 'a/one.php']];
        yield 'excluded directory, other spelling' => [['a'], ['./a/x/../b/'], ['a/Two.php', 'a/one.php']];
        yield 'excluded file' => [['a'], ['a/one.php', 'a/b'], ['a/Two.php']];
        yield 'exclusion is not a name prefix' => [['ab'], ['a'], ['ab/five.php']];
        yield 'wildcard stays in one segment' => [['a'], ['a/*.php'], ['a/b/c/four.php', 'a/b/three.php']];
        yield 'wildcard directory' => [['a', 'ab'], ['*/b/c'], ['a/Two.php', 'a/b/three.php', 'a/one.php', 'ab/five.php']];
        yield 'exclusion wins over a named file' => [['a/one.php', 'ab'], ['a'], ['ab/five.php']];
        yield 'root of the selection excluded' => [['a'], ['a'], []];
    }

    public function testSelectionBelowDirectoryNamedLikeAPattern(): void
    {
        $this->files(['[x]/a/one.php' => self::WRONG, '[x]/a/two.php' => self::WRONG]);

        $report = $this->runner()->verify(new RunRequestData("{$this->directory}/[x]", ['a'], ['a/o*.php']));

        self::assertSame(['a/two.php'], array_map(static fn ($file): string => $file->path, $report->files));
    }

    public function testConfigurationFileIsShared(): void
    {
        $this->files([
            'phpverify.json' => '{"paths": ["src"], "exclude": ["src/legacy"]}',
            'src/Money.php' => self::MONEY,
            'src/legacy/wrong.php' => self::WRONG,
            'other/wrong.php' => self::WRONG,
        ]);

        self::assertSame(0, $this->execute([])[0]);
        self::assertSame(2, $this->execute(['src/legacy'])[0], 'Configured exclusions also apply to requested paths.');
        self::assertSame(1, $this->execute(['other'])[0], 'Requested paths replace the configured ones.');
        self::assertSame(2, $this->execute([], excludes: ['src/Money.php'])[0], 'Requested exclusions are added.');
    }

    public function testConfiguredPathsAreRelativeToTheConfigurationFile(): void
    {
        $this->files(['build/verify.json' => '{"paths": ["../src"]}', 'src/wrong.php' => self::WRONG]);

        self::assertSame("build/../src/wrong.php:2 wrong [disproved] Postcondition violated.\nDeclarations: 1 (0 verified, 1 disproved, 0 unknown). Problems: 0.\n", preg_replace('/^  .*\n/m', '', $this->execute([], configuration: 'build/verify.json')[1]));
        self::assertSame(1, $this->execute([], configuration: "{$this->directory}/build/verify.json")[0]);
    }

    #[DataProvider('invalidConfigurations')]
    public function testInvalidConfigurationStopsTheRun(string $content, string $message): void
    {
        $this->files(['phpverify.json' => $content, 'src/Money.php' => self::MONEY]);

        self::assertSame([2, '', "{$message}\n"], $this->execute(['src']));
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidConfigurations(): iterable
    {
        yield 'malformed' => ['{', 'Invalid configuration file phpverify.json: Syntax error.'];
        yield 'not an object' => ['["src"]', 'Invalid configuration file phpverify.json: it must contain a JSON object.'];
        yield 'misspelled key' => ['{"excludes": []}', 'Invalid configuration file phpverify.json: unknown key "excludes".'];
        yield 'not a list' => ['{"paths": "src"}', 'Invalid configuration file phpverify.json: "paths" must be a list of strings.'];
        yield 'not a decision' => ['{"acceptAssumptions": "yes"}', 'Invalid configuration file phpverify.json: "acceptAssumptions" must be true or false.'];
        yield 'not strings' => ['{"exclude": [1]}', 'Invalid configuration file phpverify.json: "exclude" must be a list of strings.'];
        yield 'empty path' => ['{"exclude": [""]}', 'Paths and exclusions must not be empty.'];
    }

    public function testMissingConfigurationAndPaths(): void
    {
        self::assertSame([2, '', "Cannot read configuration file none.json.\n"], $this->execute(['.'], configuration: 'none.json'));
        self::assertSame([2, '', "No paths to verify: name files or directories, or list them under \"paths\" in phpverify.json.\n"], $this->execute([]));
        self::assertSame([2, '', "Unknown report format \"xml\"; use text or json.\n"], $this->execute(['.'], format: 'xml'));
    }

    public function testProblemsDoNotHideResults(): void
    {
        $this->files(['src/Money.php' => self::MONEY, 'src/broken.php' => "<?php\nfunction (", 'src/wrong.php' => self::WRONG]);

        [$exit, $output, $errors] = $this->execute(['src', 'missing']);

        self::assertSame(2, $exit);
        self::assertStringContainsString('Shop\Money::__construct [verified]', $output);
        self::assertStringContainsString("wrong [disproved] Postcondition violated.\n  ", $output);
        self::assertStringEndsWith("\nDeclarations: 2 (1 verified, 1 disproved, 0 unknown). Problems: 2.\n", $output);
        self::assertMatchesRegularExpression('~^Unknown path: missing\nsrc/broken\.php: Syntax error.* on line 2\n$~', $errors);
    }

    public function testNothingAnnotatedIsUnknown(): void
    {
        $this->files(['src/plain.php' => '<?php function plain(): void {}']);

        self::assertSame([2, '', "No annotated functions or methods found.\n"], $this->execute(['src']));
    }

    public function testJsonReport(): void
    {
        $this->files(['src/Money.php' => self::MONEY, 'src/broken.php' => '<?php (', 'src/odd.php' => self::UNSUPPORTED, 'src/wrong.php' => self::WRONG]);

        [$exit, $output, $errors] = $this->execute(['src'], format: 'json');
        $report = json_decode($output, true, flags: JSON_THROW_ON_ERROR);

        self::assertSame('', $errors);
        self::assertSame(2, $exit);
        self::assertSame(['version', 'status', 'exitCode', 'summary', 'results', 'problems', 'objectsCreatedAt', 'objectsChangedAt', 'classesExtendedIn'], array_keys($report));
        self::assertSame([1, 'unknown', 2], [$report['version'], $report['status'], $report['exitCode']]);
        self::assertSame(['files' => 4, 'declarations' => 3, 'verified' => 1, 'disproved' => 1, 'unknown' => 1], $report['summary']);
        self::assertSame([
            'file' => 'src/Money.php', 'line' => 5, 'declaration' => 'Shop\Money::__construct', 'class' => 'Shop\Money', 'name' => '__construct',
            'status' => 'verified', 'message' => 'All postconditions hold within the supported model.', 'causeLine' => null, 'counterexample' => null, 'counterexampleKind' => null, 'inputs' => [], 'assumedUndeclared' => [], 'obstacles' => [],
        ], $report['results'][0]);
        self::assertSame([6, 'unknown', null], [$report['results'][1]['causeLine'], $report['results'][1]['status'], $report['results'][1]['class']]);
        self::assertNotNull($report['results'][2]['counterexample']);
        self::assertSame('src/broken.php', $report['problems'][0]['file']);
    }

    public function testJsonReportOfAFailedRunIsStillJson(): void
    {
        [$exit, $output, $errors] = $this->execute([], format: 'json');

        self::assertSame([2, ''], [$exit, $errors]);
        self::assertSame([], json_decode($output, true, flags: JSON_THROW_ON_ERROR)['results']);
    }

    public function testUnsupportedConstructIsLocated(): void
    {
        $this->files(['odd.php' => self::UNSUPPORTED]);

        self::assertMatchesRegularExpression('/^odd\.php:2 odd \[unknown\] .+ \(line 6\)\nDeclarations: /', $this->execute(['odd.php'])[1]);
    }

    public function testLostClassTrustNamesItsCause(): void
    {
        $reader = "<?php\nnamespace Shop;\nuse PHPVerify\\Ensures;\nfinal class Purse {\n    private int \$n;\n    #[Ensures('\$this->n === 0')]\n    public function __construct() { \$this->n = 0; }\n    #[Ensures('\$result === \$this->n')]\n    public function n(): int { return \$this->n; }\n}\n";
        $this->files(['src/Purse.php' => $reader, 'src/plain.php' => '<?php function plain(): void {}', 'src/zero/Dispatch.php' => "<?php\nnamespace Shop;\n\nfunction dispatch(callable \$f, object \$o): void\n{\n    \$f(\$o);\n}\n\nfunction each(object \$o): void { \\array_walk(\$o, 'trim'); }\n", 'src/zero/Hold.php' => "<?php\nnamespace Shop;\nfunction hold(Purse \$p): array { return [\$p]; }\n", 'src/zero/Wrap.php' => "<?php\nreturn new \\ArrayObject(\$argv);\n"]);

        self::assertSame(0, $this->execute(['src/Purse.php', 'src/plain.php'])[0]);
        [$exit, $output] = $this->execute(['src']);
        self::assertSame(2, $exit);
        self::assertMatchesRegularExpression('~Shop\\\\Purse::n \[unknown\] Cannot establish operation safety\. `\$this->n`: the property may be uninitialized\. Objects of Shop\\\\Purse are not assumed well-formed: .+, at src/zero/Dispatch\.php:6, src/zero/Dispatch\.php:9, src/zero/Wrap\.php:2, since an object, .+, at src/zero/Hold\.php:3\. \(line 9\)\n  Not excluded by the proof, and possibly never reached: \$this->n = uninitialized\n~', $output);
    }

    #[DataProvider('untrustedClasses')]
    public function testUntrustedClassIsExplained(string $constructor, string $reason): void
    {
        $this->files(['a.php' => "<?php\nuse PHPVerify\\{Ensures, Requires};\nfinal class Purse {\n    private int \$n;\n    {$constructor}\n    #[Ensures('\$result === \$this->n')]\n    public function n(): int { return \$this->n; }\n}\n"]);

        self::assertStringContainsString("Purse::n [unknown] Cannot establish operation safety. `\$this->n`: the property may be uninitialized. Objects of Purse are not assumed well-formed: {$reason}. (line 7)\n", $this->execute(['a.php'])[1]);
    }

    /** @return iterable<string, array{string, string}> */
    public static function untrustedClasses(): iterable
    {
        yield 'constructor without a contract' => ['public function __construct() { $this->n = 0; }', 'its constructor has no contract'];
        yield 'no constructor' => ['', 'it has no constructor initializing every property'];
        yield 'constructor that is wrong' => ['#[Ensures(\'$this->n === 1\')] public function __construct() { $this->n = 0; }', 'its constructor is disproved'];
    }

    public function testInternalFailureIsReportedAsUnknown(): void
    {
        $this->files(['wrong.php' => self::WRONG]);
        $solver = $this->createStub(Solver::class);
        $solver->method('check')->willThrowException(new \LogicException('Broken solver.'));

        $report = (new VerificationRunner(new SourceVerifier($solver)))->verify(new RunRequestData($this->directory, ['wrong.php']));

        self::assertSame([2, 'Verification failed: Broken solver.'], [$report->status()->exitCode(), $report->problems[0]->message]);
    }

    /** @param list<string> $arguments */
    #[DataProvider('commandLines')]
    public function testStandaloneCommand(array $arguments, int $exit, string $output, string $errors): void
    {
        $this->files(['src/Money.php' => self::MONEY, 'src/wrong.php' => self::WRONG, '-odd.php' => self::MONEY]);

        $process = proc_open([PHP_BINARY, __DIR__ . '/../bin/phpverify', ...$arguments], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, $this->directory);
        [$written, $failed] = [stream_get_contents($pipes[1]), stream_get_contents($pipes[2])];

        self::assertSame($exit, proc_close($process));
        self::assertStringContainsString($output, $written);
        self::assertStringContainsString($errors, $failed);
        self::assertSame($errors === '', $failed === '');
        self::assertSame($output === '', $written === '');
    }

    /** @return iterable<string, array{list<string>, int, string, string}> */
    public static function commandLines(): iterable
    {
        yield 'verified' => [['verify', 'src/Money.php'], 0, 'src/Money.php:5 Shop\Money::__construct [verified]', ''];
        yield 'disproved' => [['verify', 'src'], 1, 'src/wrong.php:2 wrong [disproved]', ''];
        yield 'excluded' => [['verify', '--exclude=src/wrong.php', 'src'], 0, '[verified]', ''];
        yield 'json' => [['verify', '--format=json', 'src/Money.php'], 0, '"exitCode": 0', ''];
        yield 'dashed path' => [['verify', '--', '-odd.php'], 0, '-odd.php:5', ''];
        yield 'dashed path without separator' => [['verify', '-odd.php'], 2, '', 'Unknown option -odd.php'];
        yield 'unknown option' => [['verify', '--exclud=src', 'src'], 2, '', 'Usage: phpverify verify'];
        yield 'no command' => [[], 2, '', 'Usage: phpverify verify'];
        yield 'no paths' => [['verify'], 2, '', 'No paths to verify'];
        yield 'unknown path' => [['verify', 'src/Money.php', 'nope'], 2, '[verified]', 'Unknown path: nope'];
    }

    /** @param array<string, string> $files */
    private function files(array $files): void
    {
        foreach ($files as $path => $content) {
            $target = "{$this->directory}/{$path}";
            is_dir(dirname($target)) || mkdir(dirname($target), recursive: true);
            file_put_contents($target, $content);
        }
    }

    private function runner(): VerificationRunner
    {
        return new VerificationRunner(new SourceVerifier(new Z3Solver(getenv('PHPVERIFY_Z3') ?: 'z3')));
    }

    /**
     * @param list<string> $paths
     * @param list<string> $excludes
     * @return array{int, string, string} Exit code, output and error output.
     */
    private function execute(array $paths = [], array $excludes = [], ?string $configuration = null, string $format = 'text', string $directory = ''): array
    {
        $output = fopen('php://memory', 'w+');
        $errors = fopen('php://memory', 'w+');
        $exit = $this->runner()->run(new RunRequestData(rtrim("{$this->directory}/{$directory}", '/'), $paths, $excludes, $configuration, $format), new StreamReportOutput($output, $errors));

        return [$exit, stream_get_contents($output, offset: 0), stream_get_contents($errors, offset: 0)];
    }
}
