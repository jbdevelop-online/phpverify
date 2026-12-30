<?php

declare(strict_types=1);

namespace PHPVerify\Verification;

use PhpParser\Node;
use PHPVerify\Analysis\Escape\EscapeAnalysis;
use PHPVerify\Analysis\Escape\MethodResolver;
use PHPVerify\Analysis\Escape\SourceCode;
use PHPVerify\Analysis\Heap\Data\SourceFactsData;
use PHPVerify\Analysis\SourcePlace;
use PHPVerify\Analysis\SourceTreeInterface;

/**
 * Tells whether code of a source may write the private properties of a class's objects from anywhere, or create such
 * objects without their constructor.
 *
 * Code that is given an object can do so only to objects that escape: those it receives in values whose type does not
 * name their class. Code that creates objects from data concerns every class.
 */
final class ForeignWrites
{
    /** Places a reason names; the others are only counted. */
    public const int NAMED = 3;

    /** @var array{list<string>, list<string>}|null */
    private ?array $places = null;

    private ?EscapeAnalysis $escapes = null;

    /** @var array<string, string|null> */
    private array $reasons = [];

    /**
     * @param SourceCode $source The whole analysed source.
     * @param ForeignWriteScanner $scanner Finds the code.
     */
    public function __construct(private readonly SourceCode $source = new SourceCode([]), private readonly ForeignWriteScanner $scanner = new ForeignWriteScanner()) {}

    /**
     * Explains why such code may concern a class.
     *
     * @param string $class Lower-case fully qualified class name.
     * @param Node|null $declaration Declaration of the class, near which places are named first.
     * @return string|null Reason as a clause, or null when it does not.
     */
    public function reason(string $class, ?Node $declaration = null): ?string
    {
        return array_key_exists($class, $this->reasons) ? $this->reasons[$class] : $this->reasons[$class] = $this->find($class, $declaration);
    }

    /**
     * Looks for such code.
     *
     * @param string $class Lower-case fully qualified class name.
     * @param Node|null $declaration Declaration of the class.
     * @return string|null Reason as a clause, or null when there is none.
     */
    private function find(string $class, ?Node $declaration): ?string
    {
        [$creating, $given] = $this->places ??= $this->places();
        if ($creating !== []) {
            return 'code of the analysed source may create or change its objects from data, through unserialization, a database fetch, a reflection method that skips the constructor, or eval, at ' . self::nearest($creating, $declaration);
        }
        $this->escapes ??= new EscapeAnalysis($this->source);
        $revealing = $given === [] ? null : $this->escapes->revealing();
        $escape = $given === [] ? null : $this->escapes->escape($class);

        return $escape === null ? null : 'code of the analysed source may change its properties through array_walk(), mb_convert_variables(), an ArrayObject, reflection, a closure bound to it or a callable the source does not name, at '
            . self::nearest($given, $declaration) . ', since ' . ($revealing === null
                ? 'an object, its class name or an object holding it is used where no declared type names the class, at '
                : 'any object may be taken from a call stack, an exception holding one, a closure or the result of a callable the source does not name, which is not only counted or read as text, at ') . SourcePlace::of($escape);
    }

    /**
     * Lists all code that some reason given so far concerns.
     *
     * @return array{list<string>, list<string>} Places of the code that may create objects from data, and of the code that may change those it is given; empty when no reason was given.
     */
    public function concerned(): array
    {
        return array_filter($this->reasons, is_string(...)) === [] || $this->places === null ? [[], []] : $this->places;
    }

    /**
     * Names the places nearest to a declaration, so that a reason stays readable.
     *
     * @param list<string> $places Places in source order.
     * @param Node|null $declaration Declaration, or null when any place is as good.
     * @return string Places in its file, then in the directories sharing most of its path, and how many more there are.
     */
    private static function nearest(array $places, ?Node $declaration): string
    {
        $path = $declaration === null ? '' : SourcePlace::of($declaration);
        $shared = static fn (string $place): int => substr_count(substr($place, 0, strspn($place ^ $path, "\0")), '/') + (strtok($place, ':') === strtok($path, ':') ? 1 : 0);
        $more = count($places) - self::NAMED;
        if ($more > 0) {
            usort($places, static fn (string $left, string $right): int => $shared($right) <=> $shared($left));
        }

        return implode(', ', array_slice($places, 0, self::NAMED)) . ($more > 0 ? " and {$more} more places" : '');
    }

    /**
     * Finds the code that may create objects from data, and the code that may change those it is given.
     *
     * @return array{list<string>, list<string>} Distinct places of each, in source order.
     */
    private function places(): array
    {
        $facts = SourceFactsData::merged(array_map(static fn (SourceTreeInterface $tree): SourceFactsData => $tree->facts(), $this->source->trees()));
        $creating = $given = [];
        $calls = new MethodResolver($this->source);
        foreach ($this->source->trees() as $tree) {
            $nodes = $tree->nodes();
            $creating[] = self::locate($this->scanner->findCreations($nodes, $facts, $calls));
            $given[] = self::locate($this->scanner->findWrites($nodes, $facts));
        }

        return [array_values(array_unique(array_merge(...$creating))), array_values(array_unique(array_merge(...$given)))];
    }

    /**
     * Names the places of nodes of one file.
     *
     * @param list<Node> $found Nodes.
     * @return list<string> Places in the order of their lines.
     */
    private static function locate(array $found): array
    {
        usort($found, static fn (Node $left, Node $right): int => $left->getStartLine() <=> $right->getStartLine());

        return array_map(SourcePlace::of(...), $found);
    }
}
