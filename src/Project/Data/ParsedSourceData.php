<?php

declare(strict_types=1);

namespace PHPVerify\Project\Data;

use PhpParser\Node;

/**
 * Syntax tree of a file.
 */
final readonly class ParsedSourceData
{
    /**
     * @param list<Node> $nodes Name-resolved top-level nodes.
     * @param bool $isAmbiguous Whether a short opening tag outside PHP code lets the file be read in another way too, depending on the setting `short_open_tag` of the application.
     */
    public function __construct(public array $nodes, public bool $isAmbiguous) {}
}
