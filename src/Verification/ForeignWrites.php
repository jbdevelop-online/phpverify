<?php

declare(strict_types=1);

namespace PHPVerify\Verification;

use PhpParser\Node;
use PhpParser\NodeFinder;
use PHPVerify\Analysis\Escape\EscapeAnalysis;

/**
 * Tells whether code of a source may write the private properties of a class's objects from anywhere, or create such
 * objects without their constructor.
 *
 * Code that is given an object can do so only to objects that escape: those it receives in values whose type does not
 * name their class. Code that creates objects from data concerns every class.
 */
final class ForeignWrites
{
    /** @var array{list<string>, list<string>}|null */
    private ?array $places = null;

    private ?EscapeAnalysis $escapes = null;

    /** @var array<string, string|null> */
    private array $reasons = [];

    /**
     * @param list<Node> $nodes Name-resolved top-level nodes of the whole analysed source.
     * @param ForeignWriteScanner $scanner Finds the code.
     */
    public function __construct(private readonly array $nodes, private readonly ForeignWriteScanner $scanner = new ForeignWriteScanner()) {}

    /**
     * Explains why such code may concern a class.
     *
     * @param string $class Lower-case fully qualified class name.
     * @return string|null Reason as a clause, or null when it does not.
     */
    public function reason(string $class): ?string
    {
        return array_key_exists($class, $this->reasons) ? $this->reasons[$class] : $this->reasons[$class] = $this->find($class);
    }

    /**
     * Looks for such code.
     *
     * @param string $class Lower-case fully qualified class name.
     * @return string|null Reason as a clause, or null when there is none.
     */
    private function find(string $class): ?string
    {
        [$creating, $given] = $this->places ??= [$this->locate($this->scanner->findCreations($this->nodes)), $this->locate($this->scanner->findWrites($this->nodes))];
        if ($creating !== []) {
            return 'code of the analysed source may create or change its objects from data, through unserialization, a database fetch, a reflection method that skips the constructor, or eval, at ' . implode(', ', $creating);
        }
        $escape = $given === [] ? null : ($this->escapes ??= new EscapeAnalysis($this->nodes))->escape($class);

        return $escape === null ? null : 'code of the analysed source may change its properties through array_walk(), mb_convert_variables(), an ArrayObject, reflection, a closure bound to it or a callable the source does not name, at '
            . implode(', ', $given) . ', since an object, its class name or an object holding it is used where no declared type names the class, at ' . implode(', ', $this->locate([$escape]));
    }

    /**
     * Names the places of nodes.
     *
     * @param list<Node> $found Nodes of the source.
     * @return list<string> Distinct files and lines in source order.
     */
    private function locate(array $found): array
    {
        $wanted = array_fill_keys(array_map(spl_object_id(...), $found), true);
        $places = [];
        foreach ($wanted === [] ? [] : $this->nodes as $node) {
            $path = $node->getAttribute(VerificationScope::PATH_ATTRIBUTE);
            $lines = array_map(static fn (Node $cause): int => $cause->getStartLine(), (new NodeFinder())->find([$node], static fn (Node $inside): bool => isset($wanted[spl_object_id($inside)])));
            sort($lines);
            array_push($places, ...array_map(static fn (int $line): string => $path === null ? "line {$line}" : "{$path}:{$line}", $lines));
        }

        return array_values(array_unique($places));
    }
}
