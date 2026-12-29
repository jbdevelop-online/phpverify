<?php

declare(strict_types=1);

namespace PHPVerify\Generation\PhpUnit;

use PhpParser\Error;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\Yield_;
use PhpParser\Node\Identifier;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;

/**
 * Lists the tests of a file written by {@see TestClassRenderer}.
 */
final readonly class GeneratedTestReader
{
    private Parser $parser;

    /**
     * @param Parser|null $parser PHP parser; null supports the newest syntax.
     * @param Standard $printer Prints the code of tests.
     */
    public function __construct(?Parser $parser = null, private Standard $printer = new Standard())
    {
        $this->parser = $parser ?? (new ParserFactory())->createForNewestSupportedVersion();
    }

    /**
     * Lists the tests: one for each data set, and one for each test method without any. Every value compared after the
     * call is listed too, so that a test that lost one is told from the same test. Tests that differ only in how their
     * names are written, by imports or the case of method names, are listed alike.
     *
     * @param string $content Content of a generated file.
     * @return array<string, string> Code of each test, or value, by its name, which starts with that of the test method.
     */
    public function tests(string $content): array
    {
        try {
            $nodes = (new NodeTraverser(new NameResolver()))->traverse($this->parser->parse($content) ?? []);
        } catch (Error) {
            return [];
        }
        $finder = new NodeFinder();
        $methods = [];
        foreach ($finder->findInstanceOf($nodes, ClassMethod::class) as $method) {
            $method->name = new Identifier(preg_replace_callback('/^(test|provide)_?(.+)$/s', static fn (array $parts): string => "{$parts[1]}_" . TestClassNamer::snake($parts[2]), $method->name->toString()) ?? $method->name->toString());
            $methods[$method->name->toString()] = $method;
        }
        $tests = [];
        foreach (array_filter($methods, static fn (string $name): bool => str_starts_with($name, 'test_'), ARRAY_FILTER_USE_KEY) as $name => $method) {
            $code = $this->printer->prettyPrint([$method]);
            $provider = $methods['provide_' . substr($name, strlen('test_'))] ?? null;
            if ($provider === null) {
                $tests[$name] = $code;
            }
            foreach ($finder->findInstanceOf($provider->stmts ?? [], Yield_::class) as $set) {
                $printed = $this->printer->prettyPrintExpr($set);
                $test = "{$name} " . ($set->key === null ? $printed : $this->printer->prettyPrintExpr($set->key));
                $tests[$test] = "{$code}\n{$printed}";
                foreach ($this->state($set) as $observation => $value) {
                    $tests["{$test} {$observation}"] = $value;
                }
            }
        }

        return $tests;
    }

    /**
     * Lists the values a data set expects after the call, which are its last argument.
     *
     * @param Yield_ $set Data set.
     * @return array<string, string> Code of the value by that of the expression having it.
     */
    private function state(Yield_ $set): array
    {
        $arguments = $set->value instanceof Array_ ? $set->value->items : [];
        $last = array_pop($arguments)?->value;
        $state = [];
        foreach ($last instanceof Array_ ? $last->items : [] as $item) {
            if ($item->key instanceof String_ && str_starts_with($item->key->value, '$')) {
                $state[$item->key->value] = $this->printer->prettyPrintExpr($item->value);
            }
        }

        return $state;
    }
}
