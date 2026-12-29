<?php

declare(strict_types=1);

namespace PHPVerify\Project;

use PHPVerify\Project\Data\OpenNamesData;
use PHPVerify\Project\Data\SourceFileData;
use PHPVerify\Project\Data\SourceSummaryData;

/**
 * The analysed source: every file is read once, and the trees of those that a contract may depend on stay in memory.
 *
 * A contract depends on a file only through a name: it, or a declaration it depends on, names something the file
 * declares, or the file extends, implements or uses something it depends on. In contracts and comments every word may
 * be such a name, whatever its namespace, so that more files are kept than needed, never fewer.
 */
final readonly class ProjectSource
{
    /**
     * @param list<SourceFile> $files All files, in the given order.
     * @param list<SourceFile> $relevant Those a contract may depend on, in the same order.
     */
    public function __construct(public array $files, public array $relevant) {}

    /**
     * Reads files.
     *
     * @param iterable<SourceFileData> $files Paths and contents.
     * @param SourceReader $reader Parses them.
     * @param SourceSummarizer $summarizer Summarizes them.
     * @return self Source.
     */
    public static function read(iterable $files, SourceReader $reader, SourceSummarizer $summarizer = new SourceSummarizer()): self
    {
        $trees = new TreeCache();
        $read = [];
        foreach ($files as $file) {
            $read[] = $source = new SourceFile($file, $reader, $summarizer, $trees);
            if ($source->summary?->declaresContracts === true) {
                $source->keep();
            }
        }
        $relevant = self::relevant(array_filter($read, static fn (SourceFile $file): bool => $file->summary !== null), $summarizer);
        array_map(static fn (SourceFile $file) => $file->keep(), $relevant);

        return new self($read, $relevant);
    }

    /**
     * Lists the names other files may declare something for.
     *
     * @return OpenNamesData Names of the relevant files.
     */
    public function openNames(): OpenNamesData
    {
        return OpenNamesData::of(array_map(static fn (SourceFile $file): array => $file->nodes(), $this->relevant));
    }

    /**
     * Selects the files a contract may depend on.
     *
     * They include those that may give a class another name, but not what only these depend on.
     *
     * @param array<int, SourceFile> $files Files that can be parsed.
     * @param SourceSummarizer $summarizer Lists the names in declarations.
     * @return list<SourceFile> Files in the given order.
     */
    private static function relevant(array $files, SourceSummarizer $summarizer): array
    {
        $declaring = $extending = [];
        foreach ($files as $index => $file) {
            foreach (self::declared($file->summary) as $name) {
                $declaring["\\{$name}"][] = $index;
                $declaring[substr((string) strrchr("\\{$name}", '\\'), 1)][] = $index;
            }
            foreach (array_keys($file->summary->parents ?? []) as $parent) {
                $extending[$parent][] = $index;
            }
        }
        $pending = array_keys(array_filter($files, static fn (SourceFile $file): bool => $file->summary?->declaresContracts === true));
        $renaming = $pending === [] ? [] : array_keys(array_filter($files, static fn (SourceFile $file): bool => $file->summary?->renames === true));
        $selected = array_fill_keys($pending, true);
        while ($pending !== []) {
            $file = $files[array_pop($pending)];
            $names = $summarizer->names($file->nodes(), $file->summary?->declaresContracts === true);
            $reached = [
                ...array_values(array_intersect_key($declaring, $names)),
                ...array_values(array_intersect_key($extending, array_fill_keys(self::declared($file->summary), true))),
            ];
            foreach (array_diff_key(array_fill_keys(array_merge(...$reached), true), $selected) as $index => $_) {
                $selected[$index] = true;
                $pending[] = $index;
            }
        }

        return array_values(array_intersect_key($files, $selected + array_fill_keys($renaming, true)));
    }

    /**
     * Lists what a file declares.
     *
     * @param SourceSummaryData|null $summary Summary of the file.
     * @return list<string> Lower-case fully qualified names.
     */
    private static function declared(?SourceSummaryData $summary): array
    {
        return $summary === null ? [] : array_map(strval(...), array_keys($summary->functions + $summary->classes + $summary->constants));
    }
}
