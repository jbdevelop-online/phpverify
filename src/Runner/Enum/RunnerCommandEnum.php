<?php

declare(strict_types=1);

namespace PHPVerify\Runner\Enum;

/**
 * Commands of the standalone executable.
 */
enum RunnerCommandEnum: string
{
    case Verify = 'verify';
    case GenerateTests = 'generate-tests';

    /**
     * Describes what the command does.
     *
     * @return string Text without a final full stop.
     */
    public function description(): string
    {
        return match ($this) {
            self::Verify => 'Verify PHP functions and methods against their contracts',
            self::GenerateTests => 'Generate PHPUnit tests that sample verified contracts',
        };
    }

    /**
     * Lists the options of the command.
     *
     * @return list<RunOptionEnum> Options in the order of the synopsis.
     */
    public function options(): array
    {
        $shared = [RunOptionEnum::Config, RunOptionEnum::Exclude, RunOptionEnum::Format];

        return match ($this) {
            self::Verify => $shared,
            self::GenerateTests => [RunOptionEnum::Check, RunOptionEnum::Overwrite, ...$shared],
        };
    }

    /**
     * Returns the synopsis of the command.
     *
     * @return string Command line with all options.
     */
    public function synopsis(): string
    {
        $options = array_map(static fn (RunOptionEnum $option): string => "[{$option->form()}]" . ($option->isRepeatable() ? '...' : ''), $this->options());

        return "phpverify {$this->value} " . implode(' ', $options) . ' [--] [<file-or-directory>...]';
    }

    /**
     * Explains the exit statuses of the command.
     *
     * @return array<int, string> Meaning by exit status.
     */
    public function exitStatuses(): array
    {
        return match ($this) {
            self::Verify => [
                0 => 'every selected contract is verified',
                1 => 'a contract is disproved, and nothing is unknown',
                2 => 'something is unknown or could not be analysed, the arguments are invalid, or Z3 is missing or fails a trivial query',
            ],
            self::GenerateTests => [
                0 => 'every test file is as generated',
                1 => 'a test file is edited, not generated, undecided or obsolete; with --check also missing, outdated or retained',
                2 => 'the run is incomplete: a problem occurred, the arguments are invalid, or Z3 is missing or fails a trivial query',
            ],
        };
    }

    /**
     * Lists typical uses of the command.
     *
     * @return array<string, string> Purpose by command line.
     */
    public function examples(): array
    {
        return match ($this) {
            self::Verify => [
                'vendor/bin/phpverify verify' => 'the paths of phpverify.json',
                'vendor/bin/phpverify verify --exclude=src/Legacy src' => 'one directory without a part of it',
                'vendor/bin/phpverify verify --format=json src' => 'a report for tools',
            ],
            self::GenerateTests => [
                'vendor/bin/phpverify generate-tests' => 'write the tests of the paths of phpverify.json',
                'vendor/bin/phpverify generate-tests --check' => 'only check that they are current',
            ],
        };
    }
}
