<?php

declare(strict_types=1);

namespace PHPVerify\Runner;

use PHPVerify\Runner\Data\GenerationReportData;
use PHPVerify\Runner\Data\ProblemData;
use PHPVerify\Runner\Data\ReportData;
use PHPVerify\Runner\Enum\ReportFormat;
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
            if ($this->wantsJson($options)) {
                return $this->reportJson($command, $exception->getMessage(), $output);
            }
            $output->writeError("{$exception->getMessage()}\n" . $this->help->usage($command) . 'Run "phpverify help' . ($command === null ? '' : " {$command->value}") . "\" for details.\n");

            return VerificationStatus::Unknown->exitCode();
        }
    }

    /**
     * Tells whether the last report format among the options is JSON.
     *
     * @param list<string> $options Arguments that may be options.
     * @return bool True when even invalid arguments must be reported as JSON.
     */
    private function wantsJson(array $options): bool
    {
        $formats = array_filter($options, static fn (string $option): bool => str_starts_with($option, '--format='));

        return array_pop($formats) === '--format=' . ReportFormat::Json->value;
    }

    /**
     * Reports invalid arguments as the document of the command.
     *
     * @param RunnerCommandEnum|null $command Command, or null when it is unknown, which gives the document of `verify`.
     * @param string $message What is wrong with the arguments.
     * @param ReportOutputInterface $output Receives the document.
     * @return int Exit code.
     */
    private function reportJson(?RunnerCommandEnum $command, string $message, ReportOutputInterface $output): int
    {
        $problems = [new ProblemData($message)];
        $command === RunnerCommandEnum::GenerateTests
            ? ReportFormat::Json->generationReporter()->report(new GenerationReportData([], [], $problems), $output)
            : ReportFormat::Json->reporter()->report(new ReportData([], $problems), $output);

        return VerificationStatus::Unknown->exitCode();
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
