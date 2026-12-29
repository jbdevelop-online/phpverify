<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPVerify\Solver\AnswerStore;
use PHPVerify\Solver\SolverStatus;
use PHPVerify\Solver\Z3Solver;

/**
 * Answers kept between runs, whatever happened to them since.
 */
final class AnswerStoreTest extends TestCase
{
    private const string WRONG = '(not (= x x))';

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/phpverify-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->directory);
    }

    public function testDecidedAnswersAreKeptWithTheirModel(): void
    {
        $first = $this->solver()->check(['x' => 'Int'], '(= x 7)');
        self::assertSame(SolverStatus::Satisfiable, $first->status);
        self::assertSame('((x 7))', $first->model);

        $this->z3('exit 3');
        self::assertTrue($this->solver('other')->check(['x' => 'Int'], '(= x 7)')->failed, 'Another solver is not given the answer.');
        $this->z3($this->version() . "\nexit 3");
        self::assertEquals($first, $this->solver()->check(['x' => 'Int'], '(= x 7)'));
        self::assertTrue($this->solver()->check(['x' => 'Int'], '(= x 8)')->failed, 'Another query is asked.');
        self::assertTrue($this->solver(seconds: 9)->check(['x' => 'Int'], '(= x 7)')->failed, 'Another time limit asks anew.');
    }

    #[DataProvider('damages')]
    public function testDamagedAnswersAreAskedForAgain(\Closure $damage): void
    {
        self::assertSame(SolverStatus::Unsatisfiable, $this->solver()->check(['x' => 'Int'], self::WRONG)->status);
        self::assertSame(SolverStatus::Satisfiable, $this->solver()->check(['x' => 'Int'], '(= x 7)')->status);
        $contents = array_map(file_get_contents(...), $this->answers());
        self::assertCount(2, $contents);
        foreach ($this->answers() as $index => $path) {
            file_put_contents($path, $damage($contents[$index], $contents[1 - $index]));
        }

        $result = $this->solver()->check(['x' => 'Int'], '(= x 7)');

        self::assertSame(SolverStatus::Satisfiable, $result->status);
        self::assertSame('((x 7))', $result->model);
        self::assertSame(SolverStatus::Unsatisfiable, $this->solver()->check(['x' => 'Int'], self::WRONG)->status);
        self::assertEqualsCanonicalizing($contents, array_map(file_get_contents(...), $this->answers()), 'The answers are repaired.');
    }

    /** @return iterable<string, array{\Closure(string, string): string}> */
    public static function damages(): iterable
    {
        yield 'empty' => [static fn (string $own): string => ''];
        yield 'without an answer' => [static fn (string $own): string => strstr($own, "\n", true) . "\n"];
        yield 'cut off' => [static fn (string $own): string => substr($own, 0, -1)];
        yield 'extended' => [static fn (string $own): string => "{$own}\n"];
        yield 'answer of another query' => [static fn (string $own, string $other): string => $other];
        yield 'answer changed' => [static fn (string $own): string => strtr($own, ['unsat' => 'sat', "\nsat" => "\nunsat"])];
        yield 'other data' => [static fn (string $own): string => "\0\xff\n\n"];
    }

    #[DataProvider('unusable')]
    public function testAnswerThatDecidesNothingIsAskedForAgain(string $answer): void
    {
        $solver = $this->solver();
        $this->z3("tee {$this->directory}/asked | z3 \"\$@\"");
        self::assertSame(SolverStatus::Unsatisfiable, $solver->check(['x' => 'Int'], self::WRONG)->status);
        $question = $this->identity() . "\n" . file_get_contents("{$this->directory}/asked");
        $store = $this->store();
        self::assertStringStartsWith('unsat', (string) $store->find($question));
        $store->keep($question, $answer);

        self::assertSame(SolverStatus::Unsatisfiable, $this->solver()->check(['x' => 'Int'], self::WRONG)->status);
        self::assertStringStartsWith('unsat', (string) $store->find($question));
    }

    /** @return iterable<string, array{string}> */
    public static function unusable(): iterable
    {
        yield 'undecided' => ['unknown'];
        yield 'timeout' => ['timeout'];
        yield 'error' => ['(error "line 1 column 1: out of memory")'];
        yield 'without a model' => ["sat\n(error \"line 6 column 14: model is not available\")"];
        yield 'nothing' => [''];
    }

    #[DataProvider('undecided')]
    public function testFailuresAndUndecidedQueriesAreNotKept(string $script): void
    {
        $this->z3($this->version() . "\n{$script}");

        self::assertNotSame(SolverStatus::Unsatisfiable, $this->solver()->check(['x' => 'Int'], self::WRONG)->status);
        self::assertSame([], $this->answers());
    }

    /** @return iterable<string, array{string}> */
    public static function undecided(): iterable
    {
        yield 'unknown' => ['echo unknown'];
        yield 'timeout' => ['echo timeout'];
        yield 'answer before a crash' => ['echo unsat; exit 139'];
        yield 'answer with a complaint' => ['echo unsat; echo memory >&2'];
        yield 'cut off model' => ["echo sat; echo '((x '"];
        yield 'nothing' => ['true'];
    }

    public function testRunsAtTheSameTimeShareAnswers(): void
    {
        $code = 'require $argv[1]; $s = new PHPVerify\Solver\AnswerStore(); $s->open($argv[2]); $wrong = 0;'
            . 'for ($i = 0; $i < 400; $i++) { $q = "q" . $i % 7; $a = str_repeat($q, 5000); $s->keep($q, $a); $f = $s->find($q); $wrong += (int) ($f !== $a); } echo $wrong;';
        $processes = $outputs = [];
        for ($process = 0; $process < 4; $process++) {
            $processes[] = proc_open([PHP_BINARY, '-r', $code, '--', __DIR__ . '/../vendor/autoload.php', "{$this->directory}/cache"], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $outputs[$process]);
        }
        foreach ($processes as $process => $handle) {
            self::assertSame(['0', ''], array_map(stream_get_contents(...), array_values($outputs[$process])));
            self::assertSame(0, proc_close($handle));
        }
        self::assertCount(7, $this->answers());
    }

    private function solver(string $name = 'z3', int $seconds = 10): Z3Solver
    {
        if (!is_file("{$this->directory}/{$name}")) {
            file_put_contents("{$this->directory}/{$name}", "#!/bin/sh\nexec z3 \"\$@\"\n");
            chmod("{$this->directory}/{$name}", 0o755);
        }

        return new Z3Solver("{$this->directory}/{$name}", $seconds, $this->store());
    }

    /** Replaces the solver by one that runs a script. */
    private function z3(string $script): void
    {
        foreach (['z3', 'other'] as $name) {
            file_put_contents("{$this->directory}/{$name}", "#!/bin/sh\n{$script}\n");
            chmod("{$this->directory}/{$name}", 0o755);
        }
    }

    /** Returns shell code answering the question for the version as the real solver does. */
    private function version(): string
    {
        return "input=\$(cat); case \"\$input\" in *get-info*) printf '%s' \"\$input\" | z3 -in -smt2; exit;; esac";
    }

    /** Returns what identifies the solver with its command and version. */
    private function identity(): string
    {
        return "{$this->directory}/z3 -in -smt2 -T:11\n" . trim((string) shell_exec("printf '(get-info :name)\\n(get-info :version)\\n' | z3 -in -smt2"));
    }

    private function store(): AnswerStore
    {
        $store = new AnswerStore();
        $store->open("{$this->directory}/cache");

        return $store;
    }

    /** @return list<string> */
    private function answers(): array
    {
        return glob("{$this->directory}/cache/*/*") ?: [];
    }
}
