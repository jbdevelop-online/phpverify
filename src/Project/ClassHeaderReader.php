<?php

declare(strict_types=1);

namespace PHPVerify\Project;

use PhpToken;
use PHPVerify\Project\Data\ClassHeaderData;
use PHPVerify\Project\Enum\ShortTags;

/**
 * Reads the heads of the classes a file declares for PHP, whatever short tags mean.
 *
 * A file that PHP cannot load declares none. The data after `__halt_compiler` may be an archive, whose files are read too.
 */
final readonly class ClassHeaderReader
{
    /** Where the code of an archive ends. */
    private const string HALT = '~__halt_compiler~i';

    private SourceSyntax $syntax;

    private PartialTokenizer $partial;

    /**
     * @param MemoryBudget $memory Refuses sources that take more memory than there is.
     */
    public function __construct(MemoryBudget $memory = new MemoryBudget())
    {
        $this->syntax = new SourceSyntax($memory);
        $this->partial = new PartialTokenizer($memory);
    }

    /**
     * Lists the classes and traits of a file, anonymous classes included.
     *
     * @param SourceText $text Contents of the file.
     * @return list<ClassHeaderData> Heads, each once.
     * @throws MemoryLimitException When the tokens do not fit.
     */
    public function read(SourceText $text): array
    {
        $source = $text->whole();
        $headers = [];
        foreach ($source === null ? ShortTags::cases() : ShortTags::in($source) as $tags) {
            foreach ($source === null ? $this->inParts($text, $tags) : $this->atOnce($text, $source, $tags) as $header) {
                $headers["{$header->name} {$header->parent} {$header->isTrait}"] = $header;
            }
        }

        return array_values($headers);
    }

    /**
     * Reads a source that is not long.
     *
     * @param SourceText $text Contents of the file.
     * @param string $source The same.
     * @param ShortTags $tags What short tags mean.
     * @return list<ClassHeaderData> Heads.
     */
    private function atOnce(SourceText $text, string $source, ShortTags $tags): array
    {
        $tokens = $this->syntax->tokens($tags->normalize($source));
        $archive = $text->find(self::HALT);
        if ($archive !== null && $tokens !== null) {
            $halts = array_values(array_filter($tokens, static fn (PhpToken $token): bool => $token->is(T_HALT_COMPILER)));
            $archive = $halts === [] ? null : $tags->original($source, $halts[0]->pos);
        }

        return [...ClassHeaderScanner::read($tokens === null ? [] : [$tokens]), ...($archive === null ? [] : $this->archived($text, $tags, $archive))];
    }

    /**
     * Reads a long source.
     *
     * @param SourceText $text Contents of the file.
     * @param ShortTags $tags What short tags mean.
     * @return list<ClassHeaderData> Heads.
     */
    private function inParts(SourceText $text, ShortTags $tags): array
    {
        try {
            $code = $this->partial->source($text, $tags);
            $headers = ClassHeaderScanner::read($code);
            $archive = $code->getReturn();
        } catch (UnloadableException $exception) {
            [$headers, $archive] = [[], $exception->archive];
        }

        return $archive === null ? $headers : [...$headers, ...$this->archived($text, $tags, $archive)];
    }

    /**
     * Reads the sources in an archive.
     *
     * @param SourceText $text Contents of the file.
     * @param ShortTags $tags What short tags mean.
     * @param int $offset Where its data begins.
     * @return list<ClassHeaderData> Heads.
     */
    private function archived(SourceText $text, ShortTags $tags, int $offset): array
    {
        $headers = [];
        foreach ($this->partial->archived($text, $tags, $offset) as $code) {
            array_push($headers, ...ClassHeaderScanner::read($code));
        }

        return $headers;
    }
}
