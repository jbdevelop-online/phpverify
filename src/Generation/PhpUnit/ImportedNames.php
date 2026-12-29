<?php

declare(strict_types=1);

namespace PHPVerify\Generation\PhpUnit;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\NodeFinder;
use PhpParser\Parser;
use PhpParser\ParserFactory;

/**
 * Shortens the class names of one generated file and collects the imports this needs.
 *
 * Generated code identifies classes by fully qualified names, which are certain but not how PHP is commonly written.
 * The first class using a short name gets it; others sharing it, and classes of the global namespace, stay fully qualified.
 */
final class ImportedNames
{
    /** @var array<string, string> Class name by lowercase short name. */
    private array $classes = [];

    /** @var array<string, true> Imported class names. */
    private array $imports = [];

    private readonly Parser $parser;

    /**
     * @param string $namespace Namespace of the file, or an empty string.
     * @param string $class Short name of the class the file declares, which no import may take.
     * @param Parser|null $parser PHP parser; null supports the newest syntax.
     */
    public function __construct(private readonly string $namespace, string $class, ?Parser $parser = null)
    {
        $this->parser = $parser ?? (new ParserFactory())->createForNewestSupportedVersion();
        $this->classes[strtolower($class)] = ltrim("{$namespace}\\{$class}", '\\');
    }

    /**
     * Returns the name by which the file refers to a class, importing the class if needed.
     *
     * @param string $class Fully qualified name without leading backslash.
     * @return string Short name, or fully qualified name with leading backslash.
     */
    public function reference(string $class): string
    {
        $name = new Name($class);
        $short = $name->getLast();
        if ($name->isUnqualified() || strcasecmp($this->classes[strtolower($short)] ??= $class, $class) !== 0) {
            return "\\{$class}";
        }
        if (strcasecmp((string) $name->slice(0, -1), $this->namespace) !== 0) {
            $this->imports[$this->classes[strtolower($short)]] = true;
        }

        return $short;
    }

    /**
     * Rewrites an expression: classes are named as {@see reference()} does, and objects created without arguments have no empty parentheses.
     *
     * Only these places change, so that the layout of the expression remains.
     *
     * @param string $expression PHP expression with fully qualified names.
     * @return string PHP expression.
     */
    public function shorten(string $expression): string
    {
        $start = '<?php ';
        $code = "{$start}{$expression};";
        $nodes = $this->parser->parse($code) ?? [];
        $finder = new NodeFinder();
        $others = array_map(static fn (Node $node): int => spl_object_id($node->name), $finder->find($nodes, static fn (Node $node): bool => $node instanceof Expr\FuncCall || $node instanceof Expr\ConstFetch));
        $edits = [];
        foreach ($finder->find($nodes, static fn (Node $node): bool => $node instanceof Name\FullyQualified || $node instanceof Expr\New_) as $node) {
            if ($node instanceof Name) {
                if (!in_array(spl_object_id($node), $others, true)) {
                    $edits[$node->getStartFilePos()] = [$node->getEndFilePos() + 1, $this->reference($node->toString())];
                }
            } elseif ($node instanceof Expr\New_ && $node->class instanceof Name && $node->args === []) {
                $edits[$node->class->getEndFilePos() + 1] = [$node->getEndFilePos() + 1, ''];
            }
        }
        krsort($edits);
        foreach ($edits as $from => [$to, $text]) {
            $code = substr_replace($code, $text, $from, $to - $from);
        }

        return substr($code, strlen($start), -1);
    }

    /**
     * Returns the import statements in alphabetical order.
     *
     * @return list<string> PHP statements.
     */
    public function statements(): array
    {
        $classes = array_keys($this->imports);
        usort($classes, static fn (string $left, string $right): int => strcasecmp(str_replace('\\', ' ', $left), str_replace('\\', ' ', $right)));

        return array_map(static fn (string $class): string => "use {$class};", $classes);
    }
}
