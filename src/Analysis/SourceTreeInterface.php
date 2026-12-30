<?php

declare(strict_types=1);

namespace PHPVerify\Analysis;

use PhpParser\Node;
use PHPVerify\Analysis\Heap\Data\SourceFactsData;

/**
 * A part of the analysed source, such as a file, whose syntax tree need not stay in memory.
 */
interface SourceTreeInterface
{
    /**
     * Returns the syntax tree, which may be read again: equal nodes in the same order, but not the same objects.
     *
     * @return list<Node> Name-resolved top-level nodes.
     */
    public function nodes(): array;

    /**
     * Returns what judging other parts of the source requires of this one.
     *
     * @return SourceFactsData Facts.
     */
    public function facts(): SourceFactsData;
}
