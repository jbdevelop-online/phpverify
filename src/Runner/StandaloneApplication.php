<?php

declare(strict_types=1);

namespace PHPVerify\Runner;

use PHPVerify\Runner\Enum\RunnerCommandEnum;
use PHPVerify\Runner\Exception\ConfigurationException;
use PHPVerify\Runner\Output\ReportOutputInterface;
use PHPVerify\VerificationStatus;

/**
 * The standalone `phpverify` executable: help, version and the commands.
 *
 * Help and version read neither the configuration nor sources and need no solver.
 */
final readonly class StandaloneApplication
{
    /**
     * @param CommandLine $commandLine Reads the arguments of the commands.
     * @param HelpText $help Help texts.
     */
    public function __construct(private CommandLine $commandLine = new CommandLine(), private HelpText $help = new HelpText()) {}

    /**
     * Runs what the arguments ask for.
     *
     * @param list<string> $arguments Arguments after the script name.
     * @param string $workingDirectory Absolute current directory.
     * @param ReportOutputInterface $output Receives help and reports.
     * @return int Exit code.
     */
    public function run(array $arguments, string $workingDirectory, ReportOutputInterface $output): int
    {
        $name = $arguments[0] ?? null;
        if ($name === null) {
            $output->writeError($this->help->overview());

            return VerificationStatus::Unknown->exitCode();
        }
        if ($name === '--version' || $name === '-V') {
            $output->write(PackageVersion::installed()->describe() . "\n");

            return 0;
        }

        $options = $this->options($arguments);
        $asksHelp = $name === 'help' || array_intersect(['-h', '--help'], $options) !== [];
        $topic = $name === 'help' ? ($arguments[1] ?? '--help') : $name;
        $command = RunnerCommandEnum::tryFrom($topic);
        if ($asksHelp && ($command !== null || in_array($topic, ['-h', '--help'], true))) {
            $output->write($command === null ? $this->help->overview() : $this->help->command($command));

            return 0;
        }

        try {
            return match ($command) {
                RunnerCommandEnum::Verify => (new VerificationRunner())->run($this->commandLine->parse($arguments, $workingDirectory), $output),
                RunnerCommandEnum::GenerateTests => (new GenerationRunner())->run($this->commandLine->parseGeneration($arguments, $workingDirectory), $output),
                null => throw new ConfigurationException("Unknown command {$topic}; use " . implode(', ', array_column(RunnerCommandEnum::cases(), 'value')) . ' or help.'),
            };
        } catch (ConfigurationException $exception) {
            $output->writeError("{$exception->getMessage()}\n" . $this->help->usage($command) . 'Run "phpverify help' . ($command === null ? '' : " {$command->value}") . "\" for details.\n");

            return VerificationStatus::Unknown->exitCode();
        }
    }

    /**
     * Lists the arguments that may be options.
     *
     * @param list<string> $arguments Arguments after the script name.
     * @return list<string> Arguments before `--`.
     */
    private function options(array $arguments): array
    {
        $end = array_search('--', $arguments, true);

        return $end === false ? $arguments : array_slice($arguments, 0, $end);
    }
}
