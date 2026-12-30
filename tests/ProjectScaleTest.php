<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use PHPVerify\Project\Data\SourceFileData;
use PHPVerify\Project\Data\FileResultData;
use PHPVerify\Project\MemoryBudget;
use PHPVerify\Project\MemoryLimitException;
use PHPVerify\Project\ProjectSource;
use PHPVerify\Project\SourceFile;
use PHPVerify\Project\SourceReader;
use PHPVerify\Solver\Z3Solver;
use PHPVerify\SourceVerifier;
use PHPVerify\VerificationResult;

/**
 * Checks what of a large project is kept, and what its runs cost and reuse.
 */
final class ProjectScaleTest extends TestCase
{
    private const string COUNTER = '<?php namespace App; use PHPVerify\Ensures; final class Counter { private int $n = 0; #[Ensures(\'$result === 1\')] public function one(): int { return 1; } }';

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/phpverify-' . bin2hex(random_bytes(6));
        mkdir("{$this->directory}/src", recursive: true);
    }

    protected function tearDown(): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->directory);
    }

    /**
     * @param array<string, string> $files
     * @param list<string> $kept
     */
    #[DataProvider('dependencies')]
    public function testOnlyFilesAContractMayDependOnStayInMemory(array $files, array $kept): void
    {
        self::assertSame($kept, array_map(static fn (SourceFile $file): string => $file->file->path, self::read($files)->relevant));
    }

    /** @return iterable<string, array{array<string, string>, list<string>}> */
    public static function dependencies(): iterable
    {
        $contract = static fn (string $code, string $contract = 'true'): string => "<?php namespace App; #[\\PHPVerify\\Ensures('{$contract}')] {$code}";

        yield 'no contract' => [['a' => '<?php class A extends B {}', 'b' => '<?php class B {}'], []];
        yield 'nothing named' => [['a' => $contract('function f(): int { return 1; }'), 'b' => '<?php namespace App; class B {}'], ['a']];
        yield 'type of a type' => [['a' => $contract('function f(B $b): void {}'), 'b' => '<?php namespace App; class B { public C $c; }', 'c' => '<?php namespace App; class C {}', 'd' => '<?php namespace App; class D {}'], ['a', 'b', 'c']];
        yield 'same name in another namespace' => [['a' => $contract('function f(B $b): void {}'), 'b' => '<?php namespace Lib; class B {}'], ['a']];
        yield 'imported under another name' => [['a' => '<?php namespace App; use Lib\B as X; #[\PHPVerify\Ensures(\'$b instanceof X\')] function f($b): void {}', 'b' => '<?php namespace Lib; class B {}'], ['a', 'b']];
        yield 'only named in a contract' => [['a' => $contract('function f($b): void {}', '$b->size() === \Lib\LIMIT'), 'b' => '<?php namespace Lib; const LIMIT = 1;'], ['a', 'b']];
        yield 'only named in a comment' => [['a' => '<?php namespace App; /** @param list<B> $b */ #[\PHPVerify\Ensures(\'true\')] function f(array $b): void {}', 'b' => '<?php namespace App; class B {}'], ['a', 'b']];
        yield 'called function' => [['a' => $contract('function f(): int { return g(); }'), 'b' => '<?php namespace App; function g(): int { return h(); }', 'c' => '<?php namespace App; function h(): int { return 1; }'], ['a', 'b']];
        yield 'global function called without a namespace' => [['a' => $contract('function f(): int { return g(); }'), 'b' => '<?php function g(): int { return 1; }'], ['a', 'b']];
        yield 'subclass of a subclass' => [['a' => $contract('class A {}'), 'b' => '<?php class B extends \App\A {}', 'c' => '<?php class C extends B {}', 'd' => '<?php class D {}'], ['a', 'b', 'c']];
        yield 'using a trait' => [['a' => $contract('function f(B $b): void {}'), 'b' => '<?php namespace App; class B { use T; }', 't' => '<?php namespace App; trait T {}'], ['a', 'b', 't']];
        yield 'class declared inside a function' => [['a' => $contract('function f(B $b): void {}'), 'b' => '<?php namespace App; function g() { class B { public C $c; } }', 'c' => '<?php namespace App; class C {}'], ['a', 'b', 'c']];
        yield 'another name of a class' => [['a' => $contract('function f(): void {}'), 'b' => '<?php class_alias("X", "App\Y");'], ['a']];
    }

    public function testResultsDoNotDependOnWhichTreesAreKept(): void
    {
        $files = [
            'a.php' => self::COUNTER,
            'b.php' => "<?php namespace App;\n\nfunction restore(string \$data) { return unserialize(\$data); }",
            'c.php' => '<?php namespace Lib; function walk(array $a) { array_walk($a, fn (&$v) => $v = 1); }',
        ];
        $verifier = new SourceVerifier(new Z3Solver());
        $source = $verifier->read(self::sources($files));
        self::assertSame(['a.php'], array_map(static fn (SourceFile $file): string => $file->file->path, $source->relevant));
        $all = $verifier->read(self::sources($files));
        $kept = array_map(static function (SourceFile $file): SourceFile {
            $file->keep();

            return $file;
        }, $all->files);

        self::assertSame(self::messages($verifier->verifiedSource($source)->files[0]->results()), self::messages($verifier->verifiedSource(new ProjectSource($all->files, $kept))->files[0]->results()));
    }

    public function testCodeInFilesNotKeptStillEndsTheTrustInAClass(): void
    {
        $counter = '<?php namespace App; use PHPVerify\{Ensures, Invariant}; #[Invariant(\'$this->n >= 0\')] final class Counter { private int $n; #[Ensures(\'true\')] public function __construct() { $this->n = 0; } #[Ensures(\'$result >= 0\')] public function get(): int { return $this->n; } }';
        $verifier = new SourceVerifier(new Z3Solver());

        self::assertSame(['verified', 'verified'], array_column(self::messages($verifier->verifyProject(self::sources(['a.php' => $counter, 'b.php' => '<?php function f() {}']))[0]), 0));
        [, [$status, $message]] = self::messages($verifier->verifyProject(self::sources(['a.php' => $counter, 'b.php' => "<?php\n\nfunction f(\$s) { return unserialize(\$s); }"]))[0]);

        self::assertSame('unknown', $status);
        self::assertStringContainsString('at b.php:3.', $message);
    }

    public function testReasonsNameTheNearestPlacesAndCountTheOthers(): void
    {
        $files = ['src/app/Counter.php' => '<?php namespace App; use PHPVerify\{Ensures, Invariant}; #[Invariant(\'$this->n >= 0\')] final class Counter { private int $n; #[Ensures(\'$result >= 0\')] public function get(): int { return $this->n; } }'];
        foreach (['lib/a.php', 'lib/b.php', 'lib/c.php', 'src/app/z.php', 'src/y.php'] as $path) {
            $files[$path] = '<?php unserialize($_GET["a"]);';
            $this->write($path, $files[$path]);
        }
        $this->write('src/app/Counter.php', $files['src/app/Counter.php']);

        [$exit, $output] = $this->execute(['verify', 'lib', 'src']);
        self::assertSame(2, $exit);
        self::assertStringContainsString('at src/app/z.php:1, src/y.php:1, lib/a.php:1 and 2 more places', $output);
        self::assertStringContainsString("\nCode at 5 places may create objects from data: --format=json lists them.\n", $output);

        $report = json_decode($this->execute(['verify', '--format=json', 'lib', 'src'])[1], true);
        self::assertSame(['lib/a.php:1', 'lib/b.php:1', 'lib/c.php:1', 'src/app/z.php:1', 'src/y.php:1'], $report['objectsCreatedAt']);
        self::assertSame([], $report['objectsChangedAt']);
    }

    public function testMemoryDoesNotGrowWithCodeWithoutContracts(): void
    {
        $code = '<?php namespace Lib; class C%d { ' . str_repeat('function f($a) { return [$a => $a + 1, "x" => [$a, $a, $a]]; } ', 200) . '}';
        for ($file = 0; $file < 300; $file++) {
            $this->write("src/{$file}.php", sprintf(str_replace('function f(', "function f{$file}(", $code), $file));
        }
        $this->write('src/Counter.php', self::COUNTER);

        [$exit, $output, $errors] = $this->execute(['verify', 'src'], '128M');

        self::assertSame([0, ''], [$exit, $errors], $output);
    }

    public function testReachingTheMemoryLimitEndsWithAReport(): void
    {
        $this->write('src/large.php', '<?php namespace App; #[\PHPVerify\Ensures(\'true\')] function f(): void {} $a = [' . str_repeat('[1, 2, 3], ', 60_000) . '];');

        foreach (['verify', 'generate-tests'] as $command) {
            $this->write('phpverify.json', '{"tests": {"path": "tests", "namespace": "T"}}');
            [$exit, $output] = $this->execute([$command, '--format=json', 'src'], '32M');
            self::assertSame(2, $exit);
            $message = json_decode($output, true, flags: JSON_THROW_ON_ERROR)['problems'][0]['message'];
            self::assertStringContainsString('Reading src/large.php takes about ', $message);
            self::assertStringContainsString('more than the memory_limit of 32M leaves, so nothing was established.', $message);
        }

        $this->write('src/large.php', '<?php namespace App; #[\PHPVerify\Ensures(\'true\')] function f(): void {} ' . str_repeat('$a = [1, [2, [3]]]; ', 7_000));
        [$exit, , $errors] = $this->execute(['verify', 'src'], '32M');
        self::assertSame(2, $exit);
        self::assertStringContainsString('PHP stopped the run at its memory_limit of 32M, so nothing was established.', $errors);
    }

    public function testFilesTooLargeToReadOutsideTheSelectionLeaveAGap(): void
    {
        $this->write('composer.json', '{}');
        $this->write('src/Counter.php', '<?php namespace App; use PHPVerify\{Ensures, Invariant}; #[Invariant(\'$this->n >= 0\')] class Counter { private int $n = 0; #[Ensures(\'$result >= 0\')] public function n(): int { return $this->n; } }');
        $this->write('lib/data.php', '<?php return [' . str_repeat('[1, 2, 3], ', 80_000) . '];');
        self::assertSame(0, $this->execute(['verify', 'src'], '32M')[0], 'The text shows that the file extends nothing.');

        $this->write('lib/data.php', '<?php // ' . str_repeat(' ', 20 << 20));
        self::assertSame(0, $this->execute(['verify', 'src'], '64M')[0], 'It fits.');
        $this->write('lib/data.php', '<?php // ' . str_repeat(' ', 32 << 20));
        [$exit, $output] = $this->execute(['verify', 'src'], '32M');
        self::assertSame(2, $exit);
        self::assertStringContainsString('lib/data.php cannot be read', $output);
    }

    public function testLongFilesAreReadInBoundedParts(): void
    {
        $this->write('composer.json', '{}');
        $this->write('src/Rate.php', '<?php namespace App; use PHPVerify\Ensures; class Rate { protected int $v = 1; #[Ensures(\'$result === $this->v\')] public function v(): int { return $this->v; } }');
        mt_srand(1);
        $bytes = implode('', array_map(static fn (): string => pack('N', mt_rand(0, 0xFFFFFFFF)), range(1, 1 << 20)));
        $this->write('vendor/composer/tmp.zip~', "{$bytes}<?php class Q extends Z {{$bytes} trait A extends <? class R extends \\App\\Rate {{$bytes}");
        $this->write('vendor/data.php', '<?php return [' . str_repeat("['text' => 'class A extends B', 'n' => [1, 2, 3]], ", 100_000) . '];');
        $this->write('vendor/list.php', '<?php ' . str_repeat("\$a[] = ['text' => 'class A extends B', 'n' => [1, 2, 3]];\n", 100_000));

        $start = hrtime(true);
        [$exit, $output, $errors] = $this->execute(['verify', 'src'], '48M');
        self::assertSame([2, ''], [$exit, $errors], $output);
        self::assertStringContainsString('vendor/data.php, which is too large to be read, may extend it', $output, 'It is one statement.');

        unlink("{$this->directory}/vendor/data.php");
        [$exit, $output, $errors] = $this->execute(['verify', 'src'], '48M');
        self::assertSame([0, ''], [$exit, $errors], $output);
        self::assertLessThan(10, (hrtime(true) - $start) / 1e9);
    }

    public function testFilesWithClassesOfUndeclaredParentsAreAllNamed(): void
    {
        $this->write('composer.json', '{}');
        $this->write('src/Rate.php', '<?php namespace App; use PHPVerify\Ensures; class Rate { protected int $v = 1; #[Ensures(\'$result === $this->v\')] public function v(): int { return $this->v; } }');
        for ($file = 0; $file < 1_000; $file++) {
            $this->write("vendor/{$file}.php", "<?php namespace Lib; class A{$file} extends Missing{$file} { private \$own; function " . ($file % 100 === 0 ? 'v' : 'w') . '() { return $this->own; } } class B' . $file . " extends Base{$file} {}");
            $this->write("vendor/base/{$file}.php", "<?php namespace Lib; class Base{$file} {}");
        }

        [$exit, $output] = $this->execute(['verify', 'src'], '64M');
        self::assertSame(0, $exit, $output);

        $this->write('src/use.php', '<?php namespace App; #[\PHPVerify\Ensures(\'$result === $rate->v()\')] function rate(Rate $rate): int { return $rate->v(); }');
        [$exit, $output] = $this->execute(['verify', 'src'], '64M');
        self::assertSame(2, $exit);
        self::assertStringContainsString('vendor/0.php may extend it as lib\missing0, which nothing in the project declares, and 9 more files may too', $output);
        self::assertStringContainsString("\nClasses in 10 files may extend some of the source: --format=json lists them.\n", $output);
        self::assertCount(10, json_decode($this->execute(['verify', '--format=json', 'src'])[1], true)['classesExtendedIn']);
    }

    // PHP refuses a limit below what earlier tests made it take from the system.
    #[DataProvider('texts')]
    #[RunInSeparateProcess]
    public function testMemoryOfTokensIsNotUnderestimated(string $source): void
    {
        ini_set('memory_limit', '1G');
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $tokens = \PhpToken::tokenize($source);
        $needed = memory_get_peak_usage() - $before;
        self::assertNotSame([], $tokens);
        unset($tokens);
        gc_mem_caches();
        self::assertNotFalse(ini_set('memory_limit', (string) (memory_get_usage() + $needed - 1)));
        try {
            $this->expectException(MemoryLimitException::class);
            (new MemoryBudget())->admit($source);
        } finally {
            ini_set('memory_limit', '1G');
        }
    }

    /** @return iterable<string, array{string}> */
    public static function texts(): iterable
    {
        yield 'data' => ['<?php $a = [' . str_repeat('[1, 2, 3], ', 60_000) . '];'];
        yield 'brackets' => ['<?php ' . str_repeat('[', 500_000)];
        yield 'code' => ['<?php ' . str_repeat('$this->foo_bar($abc, $def); // it\'s', 1) . "\n" . str_repeat('foo_bar($abc, $def); ', 50_000)];
        yield 'text with variables' => ['<?php $a = [' . str_repeat('"a $b c {$d->e} f", ', 40_000) . '];'];
        yield 'code after a comment that a closing tag ends' => ['<?php // ?><?php ' . str_repeat('f($a, 1); ', 60_000)];
        yield 'template' => [str_repeat("<p>don't</p><?php echo \$a[1]; ?>\n", 60_000)];
    }

    public function testKeptAnswersAreReusedOnlyForTheSameQueries(): void
    {
        $this->write('phpverify.json', '{"cache": "var/cache"}');
        $this->write('src/a.php', '<?php #[PHPVerify\Ensures(\'$result === $a\')] function f(int $a): int { return $a; }');
        $log = "{$this->directory}/log";
        $this->write('z3', "#!/bin/sh\necho called >> {$log}\nexec z3 \"\$@\"\n");
        chmod("{$this->directory}/z3", 0o755);
        $calls = function (int $exit) use ($log): int {
            @unlink($log);
            [$actual, $output, $errors] = $this->execute(['verify', 'src'], solver: "{$this->directory}/z3");
            self::assertSame($exit, $actual, $output . $errors);

            return is_file($log) ? count(file($log)) : 0;
        };

        $first = $calls(0);
        self::assertGreaterThan(1, $first);
        self::assertSame(1, $calls(0), 'Only the version is asked.');

        foreach ($this->answers() as $path) {
            file_put_contents($path, str_replace('unsat', 'sat', file_get_contents($path)));
        }
        self::assertGreaterThan(1, $calls(0), 'A damaged answer is not used.');

        $this->write('src/a.php', '<?php #[PHPVerify\Ensures(\'$result === $a\')] function f(int $a): int { return $a + 0 * $a + ($a === 7 ? 1 : 0); }');
        self::assertGreaterThan(1, $calls(1));

        $this->write('z3', "#!/bin/sh\necho called >> {$log}\nif grep -q get-info /dev/stdin; then echo other; else echo unknown; fi\n");
        self::assertGreaterThan(1, $calls(2), 'Another solver is asked itself.');
    }

    public function testUnusableCacheIsReported(): void
    {
        $this->write('src/a.php', self::COUNTER);
        foreach (['{"cache": "src/a.php"}' => 'Cannot create the directory of the cache.', '{"cache": 1}' => '"cache" must be a path.'] as $configuration => $message) {
            $this->write('phpverify.json', $configuration);
            [$exit, , $errors] = $this->execute(['verify', 'src']);
            self::assertSame(2, $exit);
            self::assertStringContainsString($message, $errors);
        }
    }

    /** @return list<string> */
    private function answers(): array
    {
        return glob("{$this->directory}/var/cache/*/*");
    }

    private function write(string $path, string $content): void
    {
        is_dir(dirname("{$this->directory}/{$path}")) || mkdir(dirname("{$this->directory}/{$path}"), recursive: true);
        file_put_contents("{$this->directory}/{$path}", $content);
    }

    /**
     * @param list<string> $arguments
     * @return array{int, string, string} Exit code, output and error output.
     */
    private function execute(array $arguments, string $memory = '512M', ?string $solver = null): array
    {
        $process = proc_open([PHP_BINARY, '-d', "memory_limit={$memory}", __DIR__ . '/../bin/phpverify', ...$arguments], [1 => ['pipe', 'w'], 2 => ['file', "{$this->directory}/errors", 'w']], $pipes, $this->directory, ($solver === null ? [] : ['PHPVERIFY_Z3' => $solver]) + getenv());
        $output = stream_get_contents($pipes[1]);

        return [proc_close($process), $output, file_get_contents("{$this->directory}/errors")];
    }

    /** @param array<string, string> $files */
    private static function read(array $files): ProjectSource
    {
        return ProjectSource::read(self::sources($files), new SourceReader());
    }

    /**
     * @param array<string, string> $files
     * @return list<SourceFileData>
     */
    private static function sources(array $files): array
    {
        return array_map(static fn (string $path, string $source): SourceFileData => new SourceFileData($path, $source), array_keys($files), $files);
    }

    /** @return list<array{string, string}> */
    private static function messages(FileResultData $file): array
    {
        return array_map(static fn (VerificationResult $result): array => [$result->status->value, $result->message], $file->results);
    }
}
