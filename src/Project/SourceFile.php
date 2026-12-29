<?php

declare(strict_types=1);

namespace PHPVerify\Project;

use PhpParser\Error;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PHPVerify\Analysis\Heap\Data\SourceFactsData;
use PHPVerify\Analysis\SourceTreeInterface;
use PHPVerify\Contract\Data\LexicalScopeData;
use PHPVerify\Contract\FunctionNameResolver;
use PHPVerify\Project\Data\SourceFileData;
use PHPVerify\Project\Data\SourceSummaryData;

/**
 * A file of the analysed source, whose syntax tree is read again after it was released.
 */
final class SourceFile implements SourceTreeInterface
{
    /** Summary, or null for a file that is not valid PHP. */
    public readonly ?SourceSummaryData $summary;

    /** Why the file cannot be parsed; null when it can. */
    public readonly ?Error $error;

    /** Whether the file can be read in one way only, so that its declarations are known. */
    public readonly bool $isSettled;

    /** @var list<Node>|null */
    private ?array $nodes = null;

    private ?FunctionNameResolver $functions = null;

    /**
     * Reads the file.
     *
     * @param SourceFileData $file Path and contents.
     * @param SourceReader $reader Parses the file.
     * @param SourceSummarizer $summarizer Summarizes its syntax tree.
     * @param TreeCache $recent Releases trees that were not used recently.
     */
    public function __construct(public readonly SourceFileData $file, private readonly SourceReader $reader, SourceSummarizer $summarizer, private readonly TreeCache $recent)
    {
        try {
            $parsed = $reader->read($file->source, $this->path());
        } catch (Error $error) {
            $this->error = $error;
            $this->summary = null;
            $this->isSettled = false;

            return;
        }
        $this->error = null;
        $this->isSettled = !$parsed->isAmbiguous;
        $this->summary = $summarizer->summarize($parsed->nodes);
        $this->nodes = $parsed->nodes;
        $recent->use($this);
    }

    /** @inheritDoc */
    public function nodes(): array
    {
        if ($this->error !== null) {
            return [];
        }
        $this->recent->use($this);
        if ($this->nodes === null) {
            $this->nodes = $this->reader->read($this->file->source, $this->path())->nodes;
            $this->resolve();
        }

        return $this->nodes;
    }

    /**
     * Returns the path nodes name as their place.
     *
     * @return string|null Path; null for a source without one.
     */
    private function path(): ?string
    {
        return $this->file->path === '' ? null : $this->file->path;
    }

    /** @inheritDoc */
    public function facts(): SourceFactsData
    {
        return $this->summary->facts ?? new SourceFactsData();
    }

    /**
     * Keeps the syntax tree, so that its nodes stay the same objects.
     */
    public function keep(): void
    {
        $this->nodes();
        $this->recent->keep($this);
    }

    /**
     * Releases the syntax tree.
     */
    public function release(): void
    {
        $this->nodes = null;
    }

    /**
     * Decides what the unqualified function calls of the file mean, in its contracts too, whenever its tree is read.
     *
     * @param FunctionNameResolver $functions Resolver for the file.
     */
    public function resolveFunctions(FunctionNameResolver $functions): void
    {
        $this->functions = $functions;
        $this->resolve();
    }

    /**
     * Resolves the unqualified function calls in the tree there is.
     */
    private function resolve(): void
    {
        if ($this->functions === null || $this->nodes === null) {
            return;
        }
        $this->functions->resolve($this->nodes);
        foreach ((new NodeFinder())->find($this->nodes, static fn (Node $node): bool => LexicalScopeData::of($node) !== null) as $node) {
            LexicalScopeData::of($node)?->withFunctions($this->functions)->record($node);
        }
    }
}
