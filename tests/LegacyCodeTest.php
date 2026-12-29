<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Verification of parts of an application without namespaces, Composer autoloading or complete type declarations.
 */
final class LegacyCodeTest extends TestCase
{
    private const string APPLICATION = __DIR__ . '/Fixtures/legacy';

    /**
     * @param list<string> $arguments
     * @param array<string, string> $expected Status by declaration.
     */
    #[DataProvider('selections')]
    public function testSelectedPartsAreVerified(array $arguments, array $expected): void
    {
        self::assertSame($expected, array_column($this->verify($arguments)['results'], 'status', 'declaration'));
    }

    /** @return iterable<string, array{list<string>, array<string, string>}> */
    public static function selections(): iterable
    {
        $functions = ['discount_amount' => 'verified', 'discount_amount_wrong' => 'disproved', 'untyped_length' => 'unknown', 'display_name' => 'verified'];
        $prices = ['price::__construct' => 'verified', 'price::cents' => 'verified', 'price::covers' => 'verified', 'price::exceeds' => 'disproved', 'price_label::decimals' => 'unknown', 'make_price' => 'verified'];

        yield 'procedural file' => [['includes/functions.inc.php'], $functions];
        yield 'class and function in a file of another name' => [['includes/class.price.php'], $prices];
        yield 'several classes in a file without the PHP extension' => [['lib/Order_Line.inc'], ['Order_Line::clamp' => 'verified', 'Order_Line::total' => 'unknown', 'stock_level::missing' => 'verified']];
        yield 'directory with a template and top-level code beside it' => [['includes', 'templates', 'index.php'], $prices + $functions];
        yield 'application without its dynamic and unparsable parts' => [['--exclude=modules', '--exclude=old', '.'], $prices + $functions];
        yield 'file without contracts' => [['modules'], []];
    }

    public function testDynamicCallsCostOnlyTheProofsThatRelyOnObjects(): void
    {
        $results = array_column($this->verify(['includes', 'modules'])['results'], null, 'declaration');

        self::assertSame(['price::__construct', 'discount_amount', 'display_name'], array_keys(array_filter($results, static fn (array $result): bool => $result['status'] === 'verified')));
        self::assertSame('disproved', $results['discount_amount_wrong']['status']);
        self::assertStringContainsString('Objects of price are not assumed well-formed: ', $results['price::cents']['message']);
        self::assertStringEndsWith('at modules/Orders/dispatch.php:10, modules/Orders/dispatch.php:19.', $results['price::cents']['message']);
    }

    public function testCodePhpNoLongerParsesIsReportedBesideTheOtherResults(): void
    {
        $report = $this->verify(['includes/functions.inc.php', 'old']);

        self::assertSame(['old/php5.php'], array_column($report['problems'], 'file'));
        self::assertStringContainsString('line 2', $report['problems'][0]['message']);
        self::assertSame(['files' => 2, 'declarations' => 4, 'verified' => 2, 'disproved' => 1, 'unknown' => 1], $report['summary']);
    }

    #[DataProvider('reasons')]
    public function testUnsupportedDeclarationsNameTheirReason(string $file, string $declaration, string $reason): void
    {
        self::assertSame($reason, array_column($this->verify([$file])['results'], 'message', 'declaration')[$declaration]);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function reasons(): iterable
    {
        yield 'function without a return type' => ['includes/functions.inc.php', 'untyped_length', 'Unsupported signature: the return value has no native type, and PHP does not enforce PHPDoc.'];
        yield 'method without a return type' => ['lib/Order_Line.inc', 'Order_Line::total', 'Unsupported signature: the return value has no native type, and PHP does not enforce PHPDoc.'];
        yield 'magic method' => ['includes/class.price.php', 'price_label::decimals', 'Unsupported class type price_label: magic method __toString is not supported.'];
    }

    public function testParameterWithoutATypeIsNamed(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'phpverify');
        file_put_contents($file, "<?php /** @param int \$count */ #[\\PHPVerify\\Ensures('\$result >= 0')] function f(int \$a, \$count): int { return 0; }");
        try {
            self::assertSame('Unsupported signature: parameter $count has no native type, and PHP does not enforce PHPDoc.', $this->verify([$file])['results'][0]['message']);
        } finally {
            unlink($file);
        }
    }

    /**
     * @param list<string> $arguments
     * @return array{results: list<array<string, mixed>>, problems: list<array{file: ?string, message: string}>, summary: array<string, int>}
     */
    private function verify(array $arguments): array
    {
        $process = proc_open([PHP_BINARY, '-d', 'display_errors=1', __DIR__ . '/../bin/phpverify', 'verify', '--format=json', ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, self::APPLICATION);
        [$output, $errors] = [stream_get_contents($pipes[1]), stream_get_contents($pipes[2])];
        proc_close($process);
        self::assertSame('', $errors);

        return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    }
}
