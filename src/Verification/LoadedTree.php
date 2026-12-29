<?php

declare(strict_types=1);

namespace PHPVerify\Verification;

use PhpParser\Node;
use PHPVerify\Analysis\Heap\Data\SourceFactsData;
use PHPVerify\Analysis\SourceTreeInterface;

/**
 * A source whose syntax tree is in memory.
 */
final readonly class LoadedTree implements SourceTreeInterface
{
    /**
     * @param list<Node> $nodes Name-resolved top-level nodes.
     */
    public function __construct(private array $nodes) {}

    /** @inheritDoc */
    public function nodes(): array
    {
        return $this->nodes;
    }

    /** @inheritDoc */
    public function facts(): SourceFactsData
    {
        return (new ForeignWriteScanner())->facts($this->nodes);
    }
}
