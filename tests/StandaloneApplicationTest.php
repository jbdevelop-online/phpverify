<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPVerify\Runner\PackageVersion;

/**
 * Help, version and argument errors of the executable, where neither Z3 nor a configuration can be used.
 */
final class StandaloneApplicationTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/phpverify-help-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
        file_put_contents("{$this->directory}/phpverify.json", '{');
    }

    protected function tearDown(): void
    {
        unlink("{$this->directory}/phpverify.json");
        rmdir($this->directory);
    }

    /**
     * @param list<string> $arguments
     * @param list<string> $expected
     */
    #[DataProvider('information')]
    public function testInformationNeedsNeitherSolverNorConfiguration(array $arguments, array $expected): void
    {
        [$exit, $output, $errors] = $this->execute($arguments);

        self::assertSame([0, ''], [$exit, $errors]);
        foreach ($expected as $text) {
            self::assertStringContainsString($text, $output);
        }
    }

    /** @return iterable<string, array{list<string>, list<string>}> */
    public static function information(): iterable
    {
        $overview = ['Usage: phpverify verify [--config=FILE]', "\n  generate-tests    Generate PHPUnit tests", 'PHPVERIFY_Z3', '--version'];
        $verify = ['Usage: phpverify verify [--config=FILE] [--exclude=PATH]... [--format=text|json] [--] [<file-or-directory>...]', 'Examples:', "\n  1  a contract is disproved"];
        $generation = ['Usage: phpverify generate-tests [--check] [--overwrite=FILE]... [--config=FILE] [--exclude=PATH]... [--format=text|json] [--] [<file-or-directory>...]', "\n  --check  "];

        yield 'long option' => [['--help'], $overview];
        yield 'short option' => [['-h'], $overview];
        yield 'command' => [['help'], $overview];
        yield 'command on a command' => [['help', 'verify'], $verify];
        yield 'option of a command' => [['verify', '--help'], $verify];
        yield 'short option after others' => [['verify', '--bogus', 'src', '-h'], $verify];
        yield 'other command' => [['generate-tests', '--help'], $generation];
        yield 'other command by name' => [['help', 'generate-tests'], $generation];
        yield 'version' => [['--version'], ["PHPVerify development checkout\n"]];
        yield 'short version' => [['-V'], ["PHPVerify development checkout\n"]];
    }

    /** @param list<string> $arguments */
    #[DataProvider('mistakes')]
    public function testMistakesAreNamedWithTheCorrectForm(array $arguments, string $message, string $help): void
    {
        [$exit, $output, $errors] = $this->execute($arguments);

        self::assertSame([2, ''], [$exit, $output]);
        self::assertStringStartsWith("{$message}\nUsage: phpverify ", $errors);
        self::assertStringEndsWith("Run \"{$help}\" for details.\n", $errors);
    }

    /** @return iterable<string, array{list<string>, string, string}> */
    public static function mistakes(): iterable
    {
        $command = 'use verify, generate-tests or help.';

        yield 'mistyped command' => [['verfy', 'src'], "Unknown command verfy; {$command}", 'phpverify help'];
        yield 'help on a mistyped command' => [['help', 'verfy'], "Unknown command verfy; {$command}", 'phpverify help'];
        yield 'mistyped command with help' => [['verfy', '--help'], "Unknown command verfy; {$command}", 'phpverify help'];
        yield 'option instead of a command' => [['--check'], "Unknown command --check; {$command}", 'phpverify help'];
        yield 'value as another argument' => [['verify', '--format', 'xml'], 'Unknown option --format; write --format=text|json.', 'phpverify help verify'];
        yield 'empty value' => [['verify', '--config='], 'Unknown option --config=; write --config=FILE.', 'phpverify help verify'];
        yield 'flag with a value' => [['generate-tests', '--check=1'], 'Unknown option --check=1; write --check.', 'phpverify help generate-tests'];
        yield 'mistyped option' => [['verify', '--exclud=src'], 'Unknown option --exclud=src; a path starting with a dash follows --.', 'phpverify help verify'];
        yield 'single dash' => [['verify', '-format=json'], 'Unknown option -format=json; a path starting with a dash follows --.', 'phpverify help verify'];
    }

    /**
     * @param list<string> $arguments
     * @param list<string> $keys
     */
    #[DataProvider('jsonMistakes')]
    public function testMistakesAreReportedAsTheRequestedDocument(array $arguments, array $keys, string $message): void
    {
        [$exit, $output, $errors] = $this->execute($arguments);
        $report = json_decode($output, true, flags: JSON_THROW_ON_ERROR);

        self::assertSame([2, ''], [$exit, $errors]);
        self::assertSame($keys, array_keys($report));
        self::assertSame([1, 2, [['file' => null, 'message' => $message]]], [$report['version'], $report['exitCode'], $report['problems']]);
    }

    /** @return iterable<string, array{list<string>, list<string>, string}> */
    public static function jsonMistakes(): iterable
    {
        $verify = ['version', 'status', 'exitCode', 'summary', 'results', 'problems', 'objectsCreatedAt', 'objectsChangedAt', 'classesExtendedIn'];
        $option = 'Unknown option --chek; a path starting with a dash follows --.';

        yield 'verify' => [['verify', '--chek', '--format=json'], $verify, $option];
        yield 'generate-tests' => [['generate-tests', '--format=json', '--chek'], ['version', 'exitCode', 'summary', 'declarations', 'files', 'problems'], $option];
        yield 'unknown command' => [['verfy', '--format=json'], $verify, 'Unknown command verfy; use verify, generate-tests or help.'];
    }

    public function testLastFormatCountsAndPathsDoNot(): void
    {
        self::assertSame('', $this->execute(['verify', '--format=json', '--format=text', '--chek'])[1]);
        self::assertSame('', $this->execute(['verify', '--chek', '--', '--format=json'])[1]);
    }

    /** @param list<string> $arguments */
    #[DataProvider('runs')]
    public function testMissingSolverIsReportedOnceAndNothingIsWritten(array $arguments): void
    {
        $project = "{$this->directory}/project";
        mkdir($project);
        file_put_contents("{$project}/phpverify.json", '{"paths": ["a.php"], "tests": {"path": "tests", "namespace": "Tests"}}');
        file_put_contents("{$project}/a.php", "<?php\n#[PHPVerify\\Ensures('\$result === 1')]\nfunction one(): int { return 1; }\n#[PHPVerify\\Ensures('\$result === 2')]\nfunction two(): int { return 2; }\n");
        try {
            [$exit, $output, $errors] = $this->execute($arguments, 'project');

            self::assertSame([2, ''], [$exit, $output]);
            self::assertStringStartsWith('Cannot start the Z3 executable "/nonexistent/z3"', $errors);
            self::assertStringContainsString('PHPVERIFY_Z3', $errors);
            self::assertSame(1, substr_count($errors, "\n"));
            self::assertSame(['.', '..', 'a.php', 'phpverify.json'], scandir($project));
        } finally {
            unlink("{$project}/a.php");
            unlink("{$project}/phpverify.json");
            rmdir($project);
        }
    }

    /** @return iterable<string, array{list<string>}> */
    public static function runs(): iterable
    {
        yield 'verify' => [['verify']];
        yield 'generate-tests' => [['generate-tests']];
        yield 'generate-tests --check' => [['generate-tests', '--check']];
    }

    /** @param list<string> $arguments */
    #[DataProvider('failingSolvers')]
    public function testFailingSolverIsReportedOnceAndNothingIsWritten(array $arguments, string $script, string $reason): void
    {
        $project = "{$this->directory}/project";
        mkdir($project);
        file_put_contents("{$project}/phpverify.json", '{"paths": ["a.php"], "tests": {"path": "tests", "namespace": "Tests"}}');
        file_put_contents("{$project}/a.php", "<?php\n#[PHPVerify\\Ensures('\$result === 1')]\nfunction one(): int { return 1; }\n#[PHPVerify\\Ensures('\$result === 2')]\nfunction two(): int { return 2; }\n");
        file_put_contents("{$project}/z3", "#!/bin/sh\n{$script}\n");
        chmod("{$project}/z3", 0o755);
        try {
            [$exit, $output, $errors] = $this->execute($arguments, 'project', "{$project}/z3");

            self::assertSame([2, ''], [$exit, $output]);
            self::assertStringStartsWith("The Z3 executable \"{$project}/z3\" does not work, so nothing was verified: {$reason}. ", $errors);
            self::assertStringContainsString('PHPVERIFY_Z3', $errors);
            self::assertSame(1, substr_count($errors, "\n"));
            self::assertSame(['.', '..', 'a.php', 'phpverify.json', 'z3'], scandir($project));
        } finally {
            array_map(unlink(...), glob("{$project}/*"));
            rmdir($project);
        }
    }

    /** @return iterable<string, array{list<string>, string, string}> */
    public static function failingSolvers(): iterable
    {
        foreach (self::runs() as $name => [$arguments]) {
            yield "{$name}, error" => [$arguments, 'echo "unknown option" >&2; exit 3', 'Z3 failed: unknown option'];
            yield "{$name}, killed" => [$arguments, 'kill -9 $$', 'Z3 failed'];
            yield "{$name}, no answer" => [$arguments, 'exit 0', 'it gives no answer'];
        }
    }

    /**
     * @param list<string> $arguments
     */
    #[DataProvider('partlyFailingSolvers')]
    public function testSolverFailingOnSomeQueriesNeverPasses(array $arguments, string $condition, string $consequence): void
    {
        $solver = getenv('PHPVERIFY_Z3') ?: 'z3';
        $project = "{$this->directory}/project";
        mkdir($project);
        file_put_contents("{$project}/phpverify.json", '{"paths": ["a.php"], "tests": {"path": "tests", "namespace": "Tests"}}');
        file_put_contents("{$project}/a.php", "<?php\n#[PHPVerify\\Ensures('\$result === 1')]\nfunction one(): int { return 1; }\n#[PHPVerify\\Ensures('\$result === \$value')]\nfunction same(int \$value): int { return \$value; }\n");
        file_put_contents("{$project}/z3", "#!/bin/sh\nquery=\$(cat)\nif {$condition}; then echo broken >&2; exit 3; fi\nprintf '%s\\n' \"\$query\" | exec {$solver} \"\$@\"\n");
        chmod("{$project}/z3", 0o755);
        try {
            [$exit, , $errors] = $this->execute($arguments, 'project', "{$project}/z3");

            self::assertSame(2, $exit);
            self::assertMatchesRegularExpression('~^The Z3 executable "' . preg_quote("{$project}/z3") . "\" failed on (1 query|\\d+ queries), so {$consequence}: Z3 failed: broken\\. .*PHPVERIFY_Z3~m", $errors);
            self::assertSame(['.', '..', 'a.php', 'phpverify.json', 'z3'], scandir($project));
        } finally {
            array_map(unlink(...), glob("{$project}/*"));
            rmdir($project);
        }
    }

    /** @return iterable<string, array{list<string>, string, string}> */
    public static function partlyFailingSolvers(): iterable
    {
        $duringVerification = 'case "$query" in *"declare-const v_value"*) true;; *) false;; esac';
        $duringGeneration = 'case "$*" in *-T:3*) true;; *) false;; esac';
        foreach (self::runs() as $name => [$arguments]) {
            yield "{$name}, one declaration" => [$arguments, $duringVerification, 'the verification is incomplete'];
        }
        yield 'generate-tests, only generation' => [['generate-tests'], $duringGeneration, 'the tests are incomplete'];
        yield 'generate-tests --check, only generation' => [['generate-tests', '--check'], $duringGeneration, 'the tests are incomplete'];
    }

    public function testMissingCommandNeverPasses(): void
    {
        [$exit, $output, $errors] = $this->execute([]);

        self::assertSame([2, ''], [$exit, $output]);
        self::assertStringContainsString("\nCommands:\n  verify ", $errors);
    }

    public function testArgumentsAfterTheSeparatorArePaths(): void
    {
        self::assertSame([2, '', "Invalid configuration file phpverify.json: Syntax error.\n"], $this->execute(['verify', '--', '--help']));
    }

    public function testVersionIsThatOfTheInstalledPackage(): void
    {
        self::assertSame('PHPVerify v1.2.3', (new PackageVersion('shop/application', 'v1.2.3'))->describe());
        self::assertSame('PHPVerify development checkout', (new PackageVersion('jbumaniss/phpverify', 'dev-main'))->describe());
        self::assertSame('PHPVerify unknown version', (new PackageVersion('shop/application', null))->describe());
    }

    /**
     * @param list<string> $arguments
     * @return array{int, string, string} Exit code, output and error output.
     */
    private function execute(array $arguments, string $directory = '.', string $solver = '/nonexistent/z3'): array
    {
        $process = proc_open([PHP_BINARY, __DIR__ . '/../bin/phpverify', ...$arguments], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, "{$this->directory}/{$directory}", ['PHPVERIFY_Z3' => $solver] + getenv());
        [$output, $errors] = [stream_get_contents($pipes[1]), stream_get_contents($pipes[2])];

        return [proc_close($process), $output, $errors];
    }
}
