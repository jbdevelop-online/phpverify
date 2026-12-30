<?php

declare(strict_types=1);

namespace PHPVerify\Analysis;

use PhpParser\Node;

/**
 * Names the place of a syntax node.
 */
final class SourcePlace
{
    /** Attribute holding the path of the file a node is in; absent for a source without one. */
    public const string PATH = 'sourcePath';

    /**
     * Names the place of a node.
     *
     * @param Node $node Any node.
     * @return string `path:line`, or `line n` without a path.
     */
    public static function of(Node $node): string
    {
        $path = $node->getAttribute(self::PATH);

        return is_string($path) ? "{$path}:{$node->getStartLine()}" : "line {$node->getStartLine()}";
    }
}
