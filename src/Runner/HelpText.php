<?php

declare(strict_types=1);

namespace PHPVerify\Runner;

use PHPVerify\Runner\Enum\RunnerCommandEnum;
use PHPVerify\Runner\Enum\RunOptionEnum;

/**
 * Help of the standalone executable.
 */
final readonly class HelpText
{
    /**
     * Describes the executable and its commands.
     *
     * @return string Lines ending with a line break.
     */
    public function overview(): string
    {
        $commands = array_column(array_map(static fn (RunnerCommandEnum $command): array => [$command->value, $command->description()], RunnerCommandEnum::cases()), 1, 0);

        return "PHPVerify verifies PHP functions and methods against the contracts in their attributes.\n\n"
            . $this->usage()
            . "\nCommands:\n" . $this->table([...$commands, 'help [<command>]' => 'Show this help or that of a command'])
            . "\nOptions:\n" . $this->table(['-h, --help' => 'Show help', '-V, --version' => 'Show the installed version'])
            . "\nEnvironment:\n" . $this->table(['PHPVERIFY_Z3' => 'Z3 executable; z3 on the PATH is used when it is not set'])
            . "\nRun \"phpverify help <command>\" for options, examples and exit statuses.\n";
    }

    /**
     * Describes one command.
     *
     * @param RunnerCommandEnum $command Command.
     * @return string Lines ending with a line break.
     */
    public function command(RunnerCommandEnum $command): string
    {
        $options = array_column(array_map(
            static fn (RunOptionEnum $option): array => [$option->form(), $option->description() . ($option->isRepeatable() ? '; can be repeated' : '')],
            $command->options(),
        ), 1, 0);

        return "{$command->description()}.\n\n"
            . $this->usage($command)
            . "\nArguments:\n" . $this->table(['<file-or-directory>' => 'Files and directories to analyse instead of the configured ones', '--' => 'Everything after it is a path, even with a leading dash'])
            . "\nOptions:\n" . $this->table([...$options, '-h, --help' => 'Show this help'])
            . "\nExamples:\n" . $this->table($command->examples())
            . "\nExit statuses:\n" . $this->table($command->exitStatuses());
    }

    /**
     * Returns the synopsis of one command or of all.
     *
     * @param RunnerCommandEnum|null $command Command, or null for all.
     * @return string Lines ending with a line break.
     */
    public function usage(?RunnerCommandEnum $command = null): string
    {
        $synopses = array_map(static fn (RunnerCommandEnum $command): string => $command->synopsis(), $command === null ? RunnerCommandEnum::cases() : [$command]);

        return 'Usage: ' . implode("\n       ", $synopses) . "\n";
    }

    /**
     * Aligns terms with their explanations.
     *
     * @param array<int|string, string> $rows Explanation by term.
     * @return string Indented lines.
     */
    private function table(array $rows): string
    {
        $width = max(array_map(static fn (int|string $term): int => strlen((string) $term), array_keys($rows)));

        return implode('', array_map(static fn (int|string $term, string $text): string => '  ' . str_pad((string) $term, $width) . "  {$text}\n", array_keys($rows), $rows));
    }
}
