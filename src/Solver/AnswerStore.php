<?php

declare(strict_types=1);

namespace PHPVerify\Solver;

use RuntimeException;

/**
 * Keeps what a solver answered between runs, in a directory.
 *
 * An answer is found again only by everything it depends on, so that a change of the source, of this package or of the
 * solver asks the solver anew. Each answer is in a file of its own, which appears complete or not at all and carries a
 * digest, so that runs may share the directory and damage is noticed. The digest is no signature: whoever can write to the
 * directory can forge a proof, so it must be as trustworthy as the source.
 */
final class AnswerStore
{
    private ?string $directory = null;

    /** @var array<string, string> What each solver says it is, by command. */
    private array $solvers = [];

    /**
     * Uses a directory from now on.
     *
     * @param string|null $directory Absolute path, created when missing; null keeps nothing.
     * @throws RuntimeException When it cannot be created or written.
     */
    public function open(?string $directory): void
    {
        $this->directory = null;
        $this->solvers = [];
        if ($directory !== null && !is_dir($directory) && !@mkdir($directory, 0o755, true) && !is_dir($directory)) {
            throw new RuntimeException('Cannot create the directory of the cache.');
        }
        if ($directory !== null && !is_writable($directory)) {
            throw new RuntimeException('Cannot write to the directory of the cache.');
        }
        $this->directory = $directory;
    }

    /**
     * Tells whether answers are kept.
     *
     * @return bool False without a directory.
     */
    public function isOpen(): bool
    {
        return $this->directory !== null;
    }

    /**
     * Identifies a solver, asking it only once after the directory was opened.
     *
     * @param string $command Command that runs it.
     * @param \Closure(): string $ask Asks it for its name and version.
     * @return string Text that differs for another command or version.
     */
    public function identify(string $command, \Closure $ask): string
    {
        return "{$command}\n" . ($this->solvers[$command] ??= $ask());
    }

    /**
     * Finds an answer.
     *
     * @param string $question Everything the answer depends on.
     * @return string|null Answer, or null when none is kept or it is damaged.
     */
    public function find(string $question): ?string
    {
        $path = $this->path($question);
        $content = $path === null || !is_file($path) ? false : @file_get_contents($path);
        [$digest, $answer] = $content === false ? ['', ''] : [...explode("\n", $content, 2), ''];

        return $content !== false && $digest === hash('sha256', $question . $answer) ? $answer : null;
    }

    /**
     * Keeps an answer; one that cannot be written is only asked for again.
     *
     * @param string $question Everything the answer depends on.
     * @param string $answer Answer.
     */
    public function keep(string $question, string $answer): void
    {
        $path = $this->path($question);
        $temporary = $path === null || (!is_dir(dirname($path)) && !@mkdir(dirname($path), 0o755) && !is_dir(dirname($path))) ? false : @tempnam(dirname($path), 'new');
        if ($path === null || $temporary === false) {
            return;
        }
        $content = hash('sha256', $question . $answer) . "\n" . $answer;
        if (@file_put_contents($temporary, $content) !== strlen($content) || !@rename($temporary, $path)) {
            @unlink($temporary);
        }
    }

    /**
     * Names the file of an answer.
     *
     * @param string $question Everything the answer depends on.
     * @return string|null Path, or null without a directory.
     */
    private function path(string $question): ?string
    {
        $name = hash('sha256', $question);

        return $this->directory === null ? null : "{$this->directory}/" . substr($name, 0, 2) . '/' . substr($name, 2);
    }
}
