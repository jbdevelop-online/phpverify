<?php

declare(strict_types=1);

namespace PHPVerify\Project;

use PhpParser\Error;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PHPVerify\Contract\SelfTypeResolver;
use PHPVerify\Project\Data\ParsedSourceData;
use PHPVerify\Project\Enum\ShortTags;

/**
 * Parses files and resolves their names, `self` in classes included, except for functions whose declaration depends on other files.
 */
final readonly class SourceReader
{
    private Parser $parser;

    private ShortTagParser $ambiguous;

    /**
     * @param Parser|null $parser Source parser; null uses the host PHP version.
     * @param MemoryBudget $memory Refuses files that take more memory than there is.
     */
    public function __construct(?Parser $parser = null, private MemoryBudget $memory = new MemoryBudget())
    {
        $this->parser = $parser ?? (new ParserFactory())->createForHostVersion();
        $this->ambiguous = new ShortTagParser();
    }

    /**
     * Parses a file.
     *
     * @param string $source PHP source.
     * @param string|null $path Path its nodes name as their place; null for none.
     * @return ParsedSourceData Syntax tree.
     * @throws Error When the source is not valid PHP.
     * @throws MemoryLimitException When the source is too large for `memory_limit`.
     */
    public function read(string $source, ?string $path = null): ParsedSourceData
    {
        $this->memory->admit($source, $path);
        $nodes = $this->parser->parse($source) ?? [];
        $isAmbiguous = ShortTags::divide($source, $this->parser->getTokens());

        return new ParsedSourceData(self::resolved($nodes, $path), $isAmbiguous);
    }

    /**
     * Parses a file in every way in which PHP may read it.
     *
     * @param string $source PHP source.
     * @return list<Node> Name-resolved top-level nodes of all readings; none of those that are not valid PHP.
     * @throws MemoryLimitException When the source is too large for `memory_limit`.
     * @throws NestedTagException When it cannot be told how PHP reads it.
     */
    public function readings(string $source): array
    {
        $meanings = ShortTags::in($source);
        if (count($meanings) === 1) {
            try {
                return $this->read($source)->nodes;
            } catch (Error) {
                return [];
            }
        }
        $nodes = [];
        foreach ($meanings as $tags) {
            $this->memory->admit($source);
            array_push($nodes, ...self::resolved($this->ambiguous->nodes($source, $tags) ?? []));
        }

        return $nodes;
    }

    /**
     * Resolves the names in a syntax tree.
     *
     * @param array<Node> $nodes Top-level nodes.
     * @param string|null $path Path they name as their place; null for none.
     * @return list<Node> The same nodes.
     */
    private static function resolved(array $nodes, ?string $path = null): array
    {
        $names = new NameResolver();

        return array_values((new NodeTraverser($names, new SelfTypeResolver($names->getNameContext()), new PlaceRecorder($path)))->traverse($nodes));
    }
}
