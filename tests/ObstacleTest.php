<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPVerify\Runner\Data\ReportData;
use PHPVerify\Project\Data\FileResultData;
use PHPVerify\Runner\Output\StreamReportOutput;
use PHPVerify\Runner\Report\JsonReporter;
use PHPVerify\Runner\Report\TextReporter;
use PHPVerify\Solver\Z3Solver;
use PHPVerify\SourceVerifier;
use PHPVerify\VerificationResult;

/**
 * Checks that a declaration names everything in it that is not supported, and nothing that is.
 */
final class ObstacleTest extends TestCase
{
    /** @param array<int, list<string>> $obstacles */
    #[DataProvider('bodies')]
    public function testEveryUnsupportedConstructIsNamed(string $body, string $message, array $obstacles): void
    {
        $result = self::verify("function f(int \$a): int\n{\n{$body}\n}\nfunction known(int \$a): int { return \$a; }");

        self::assertStringStartsWith($message, $result->message);
        self::assertSame($obstacles, $result->obstacles);
    }

    /** @return iterable<string, array{string, string, array<int, list<string>>}> */
    public static function bodies(): iterable
    {
        yield 'one' => ["echo \$a;\nreturn \$a;", 'Unsupported statement: Stmt_Echo', []];
        yield 'the same one twice' => ["echo \$a;\necho 1;\nreturn \$a;", 'Unsupported statement: Stmt_Echo', [5 => ['Unsupported statement: Stmt_Echo']]];
        yield 'in branches' => [
            "if (\$a > 1) {\nglobal \$x;\n} elseif (\$a > 0) {\n\$b = clone \$a;\n} else {\nforeach ([1] as \$v) {\n\$b = @\$v;\n}\n}\nreturn \$a;",
            'Unsupported statement: Stmt_Global',
            [7 => ['Unsupported side-effecting expression: Expr_Clone'], 10 => ['Unsupported expression: Expr_ErrorSuppress']],
        ];
        yield 'nested in one expression' => ["return \$a + (print 1) + (include 'x');", 'Unsupported side-effecting expression: Expr_Print', [4 => ['Unsupported side-effecting expression: Expr_Include']]];
        yield 'not inside a closure' => ["\$f = function () {\necho 1;\n};\nreturn \$a;", 'Unsupported expression: Expr_Closure', []];
        yield 'calls' => ["\$b = known(\$a);\n\$c = \\similar_text('a', 'a');\n\$d = \\strlen('a');\nreturn \$a;", 'Call to known() cannot be verified', [4 => ['Unsupported call to known()'], 5 => ['Unsupported call to similar_text()']]];
        yield 'writes that are supported' => ["\$b = [];\n\$b[] = \$a;\n\$b[0] = 1;\n\$a++;\n\$c = \$a ?: throw new \\LogicException();\necho 1;\nreturn \$a;", 'Unsupported statement: Stmt_Echo', []];
        yield 'anonymous class' => ["\$b = new class { function g() { echo 1; } };\necho 1;\nreturn \$a;", 'Unsupported expression: Expr_New', [5 => ['Unsupported statement: Stmt_Echo']]];
    }

    public function testNothingIsNamedWhereTheAnalysisWasComplete(): void
    {
        self::assertSame([], self::verify('function f(int $a): int { return $a + 1; }')->obstacles);
    }

    #[DataProvider('owners')]
    public function testMethodsOutsideAnalysedClassesAreExplained(string $code, string $message): void
    {
        $results = (new SourceVerifier(new Z3Solver()))->verify("<?php {$code}");

        self::assertStringContainsString($message, $results[0]->message);
    }

    /** @return iterable<string, array{string, string}> */
    public static function owners(): iterable
    {
        $method = '#[\PHPVerify\Ensures(\'true\')] public function m(): void {}';

        yield 'anonymous class' => ["\$a = new class { {$method} };", 'Unsupported method of an anonymous class'];
        yield 'conditional class' => ["if (true) { class A { {$method} } }", 'or of a class declared inside a function or condition'];
        yield 'trait' => ["trait T { {$method} }", 'Unsupported method of a trait'];
    }

    public function testReportsListThem(): void
    {
        $report = new ReportData([new FileResultData('a.php', [self::verify("function f(int \$a): int\n{\necho 1;\necho 2;\nreturn \$a;\n}")])]);

        self::assertStringContainsString("Stmt_Echo (line 4)\n  Also not supported: statement: Stmt_Echo (line 5)\n", self::written(new TextReporter(), $report));
        self::assertSame([['line' => 5, 'message' => 'Unsupported statement: Stmt_Echo']], json_decode(self::written(new JsonReporter(), $report), true)['results'][0]['obstacles']);
    }

    private static function written(TextReporter|JsonReporter $reporter, ReportData $report): string
    {
        $stream = fopen('php://memory', 'w+');
        $reporter->report($report, new StreamReportOutput($stream, $stream));

        return stream_get_contents($stream, offset: 0);
    }

    private static function verify(string $code): VerificationResult
    {
        return (new SourceVerifier(new Z3Solver()))->verify("<?php\n#[\\PHPVerify\\Ensures('\$result === \$a')] {$code}")[0];
    }
}
