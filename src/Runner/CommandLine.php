<?php

declare(strict_types=1);

namespace PHPVerify\Runner;

use PHPVerify\Runner\Data\GenerationRequestData;
use PHPVerify\Runner\Data\RunRequestData;
use PHPVerify\Runner\Enum\RunnerCommandEnum;
use PHPVerify\Runner\Enum\RunOptionEnum;
use PHPVerify\Runner\Exception\ConfigurationException;

/**
 * Reads the arguments of the standalone `phpverify` command.
 */
final readonly class CommandLine
{
    /**
     * Tells whether the arguments name the command generating tests.
     *
     * @param list<string> $arguments Arguments after the script name.
     * @return bool True for `generate-tests`.
     */
    public function isGeneration(array $arguments): bool
    {
        return ($arguments[0] ?? null) === RunnerCommandEnum::GenerateTests->value;
    }

    /**
     * Turns the arguments of `generate-tests` into a request.
     *
     * @param list<string> $arguments Arguments after the script name.
     * @param string $workingDirectory Absolute current directory.
     * @return GenerationRequestData Options of the run.
     * @throws ConfigurationException When the command or an option is unknown.
     */
    public function parseGeneration(array $arguments, string $workingDirectory): GenerationRequestData
    {
        [$request, $options] = $this->request(RunnerCommandEnum::GenerateTests, $arguments, $workingDirectory);

        return new GenerationRequestData($request, $options['check'] !== [], $options['overwrite']);
    }

    /**
     * Turns the arguments of `verify` into a request.
     *
     * @param list<string> $arguments Arguments after the script name.
     * @param string $workingDirectory Absolute current directory.
     * @return RunRequestData Options of the run.
     * @throws ConfigurationException When the command or an option is unknown.
     */
    public function parse(array $arguments, string $workingDirectory): RunRequestData
    {
        return $this->request(RunnerCommandEnum::Verify, $arguments, $workingDirectory)[0];
    }

    /**
     * Reads the options of a command.
     *
     * @param RunnerCommandEnum $command Expected command.
     * @param list<string> $arguments Arguments after the script name.
     * @param string $workingDirectory Absolute current directory.
     * @return array{RunRequestData, array<string, list<string>>} Request, and the values given for each option.
     * @throws ConfigurationException When the command or an option is unknown.
     */
    private function request(RunnerCommandEnum $command, array $arguments, string $workingDirectory): array
    {
        if (array_shift($arguments) !== $command->value) {
            throw new ConfigurationException("The command is not {$command->value}.");
        }

        $paths = [];
        $options = array_fill_keys(array_column($command->options(), 'value'), []);
        while ($arguments !== []) {
            $argument = array_shift($arguments);
            if ($argument === '--') {
                $paths = [...$paths, ...$arguments];
                break;
            }
            if (!str_starts_with($argument, '-')) {
                $paths[] = $argument;
                continue;
            }
            [$option, $value] = $this->option($command, $argument);
            $options[$option->value][] = $value;
        }

        return [new RunRequestData(
            $workingDirectory,
            $paths,
            $options['exclude'],
            array_pop($options['config']),
            array_pop($options['format']) ?? 'text',
        ), $options];
    }

    /**
     * Reads one option.
     *
     * @param RunnerCommandEnum $command Command having the option.
     * @param string $argument Argument starting with a dash.
     * @return array{RunOptionEnum, string} Option and its value, which is empty for flags.
     * @throws ConfigurationException When the command has no such option or its form is wrong.
     */
    private function option(RunnerCommandEnum $command, string $argument): array
    {
        [$name, $value] = [...explode('=', $argument, 2), null];
        $option = str_starts_with($name, '--') ? RunOptionEnum::tryFrom(substr($name, 2)) : null;
        if ($option === null || !in_array($option, $command->options(), true)) {
            throw new ConfigurationException("Unknown option {$argument}; a path starting with a dash follows --.");
        }
        if ($option->hasValue() ? ($value ?? '') === '' : $value !== null) {
            throw new ConfigurationException("Unknown option {$argument}; write {$option->form()}.");
        }

        return [$option, $value ?? ''];
    }
}
