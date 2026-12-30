<?php

declare(strict_types=1);

namespace PHPVerify\Project;

/**
 * Bounds the syntax trees in memory besides those that must stay: the least recently used are released.
 */
final class TreeCache
{
    /** @var array<int, SourceFile> Files whose trees may be released, the least recently used first. */
    private array $files = [];

    /** @var array<int, true> */
    private array $kept = [];

    private int $size = 0;

    /**
     * @param int $limit Most bytes of source whose trees are held; a tree takes about 25 times as much.
     */
    public function __construct(private readonly int $limit = 1 << 20) {}

    /**
     * Records the use of a file's tree and releases others.
     *
     * @param SourceFile $file File about to provide its tree.
     */
    public function use(SourceFile $file): void
    {
        $id = spl_object_id($file);
        if (isset($this->kept[$id])) {
            return;
        }
        $this->remove($file);
        $this->files[$id] = $file;
        $this->size += strlen($file->file->source);
        while ($this->size > $this->limit && count($this->files) > 1) {
            $oldest = $this->files[array_key_first($this->files)];
            $this->remove($oldest);
            $oldest->release();
        }
    }

    /**
     * Exempts a file, whose tree is never released from then on.
     *
     * @param SourceFile $file File.
     */
    public function keep(SourceFile $file): void
    {
        $this->remove($file);
        $this->kept[spl_object_id($file)] = true;
    }

    /**
     * Forgets a file.
     *
     * @param SourceFile $file File.
     */
    private function remove(SourceFile $file): void
    {
        if (isset($this->files[spl_object_id($file)])) {
            unset($this->files[spl_object_id($file)]);
            $this->size -= strlen($file->file->source);
        }
    }
}
