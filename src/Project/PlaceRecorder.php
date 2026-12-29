<?php

declare(strict_types=1);

namespace PHPVerify\Project;

use PhpParser\Node;
use PhpParser\NodeVisitorAbstract;
use PHPVerify\Analysis\SourcePlace;

/**
 * Keeps of the positions and comments of nodes what the analysis uses: the file, the line and documentation comments.
 *
 * Nodes of one line share these attributes, which halves the memory of a syntax tree.
 */
final class PlaceRecorder extends NodeVisitorAbstract
{
    /** Attributes of php-parser that nothing reads. */
    private const array UNUSED = ['startTokenPos' => true, 'endTokenPos' => true, 'startFilePos' => true, 'endFilePos' => true, 'endLine' => true, 'startLine' => true, 'comments' => true];

    /** @var array<int, array<string, mixed>> Attributes by line. */
    private array $places = [];

    /**
     * @param string|null $path Path of the file; null for none.
     */
    public function __construct(private readonly ?string $path) {}

    /**
     * Replaces the attributes of a node.
     *
     * @inheritDoc
     */
    public function leaveNode(Node $node): null
    {
        $place = $this->places[$node->getStartLine()] ??= ['startLine' => $node->getStartLine()] + ($this->path === null ? [] : [SourcePlace::PATH => $this->path]);
        $documentation = $node->getDocComment();
        $others = array_diff_key($node->getAttributes(), self::UNUSED) + ($documentation === null ? [] : ['comments' => [$documentation]]);
        $node->setAttributes($others === [] ? $place : $place + $others);

        return null;
    }
}
