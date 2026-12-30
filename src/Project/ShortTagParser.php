<?php

declare(strict_types=1);

namespace PHPVerify\Project;

use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Parser;
use PhpParser\Parser\Php8;
use PhpParser\PhpVersion;
use PhpToken;
use PHPVerify\Project\Enum\ShortTags;
use RangeException;

/**
 * Parses sources whose meaning depends on short tags, by the rules of the newest supported version of PHP.
 */
final class ShortTagParser
{
    /** @var array<string, Parser> Parsers by the meaning of short tags, created when they are needed. */
    private array $parsers = [];

    /**
     * Splits a source into tokens.
     *
     * @param string $source PHP source.
     * @param ShortTags $tags What short tags mean.
     * @return list<PhpToken>|null Tokens, or null when it is no valid PHP.
     * @throws NestedTagException When it cannot be told how PHP reads it, though it is valid up to there.
     */
    public function tokens(string $source, ShortTags $tags): ?array
    {
        return $this->read($source, $tags, static fn (Parser $parser): array => array_values($parser->getTokens()));
    }

    /**
     * Parses a source.
     *
     * @param string $source PHP source.
     * @param ShortTags $tags What short tags mean.
     * @return list<Node>|null Top-level nodes, or null when it is no valid PHP.
     * @throws NestedTagException When it cannot be told how PHP reads it, though it is valid up to there.
     */
    public function nodes(string $source, ShortTags $tags): ?array
    {
        return $this->read($source, $tags, static fn (Parser $parser, array $nodes): array => array_values($nodes));
    }

    /**
     * Parses a source and makes the parser forget it.
     *
     * @template T
     * @param string $source PHP source.
     * @param ShortTags $tags What short tags mean.
     * @param \Closure(Parser, array<Node>): T $result Selects the result.
     * @return T|null Result, or null when the source is no valid PHP.
     * @throws NestedTagException When it cannot be told how PHP reads it, though it is valid up to there.
     */
    private function read(string $source, ShortTags $tags, \Closure $result): mixed
    {
        $version = PhpVersion::getNewestSupported();
        $parser = $this->parsers[$tags->name] ??= new Php8(new ShortTagLexer($tags, $version), $version);
        try {
            return $result($parser, $parser->parse($source) ?? []);
        } catch (Error) {
            return null;
        } catch (RangeException) {
            throw new NestedTagException();
        } finally {
            $parser->parse('');
        }
    }
}
