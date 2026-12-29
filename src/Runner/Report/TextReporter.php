<?php

declare(strict_types=1);

namespace PHPVerify\Runner\Report;

use PHPVerify\Runner\Data\ReportData;
use PHPVerify\Runner\Output\ReportOutputInterface;
use PHPVerify\CounterexampleKind;
use PHPVerify\VerificationResult;
use PHPVerify\VerificationStatus;

/**
 * Writes one line per declaration for people, and problems to the error output.
 */
final readonly class TextReporter implements ReporterInterface
{
    /** @inheritDoc */
    public function report(ReportData $report, ReportOutputInterface $output): void
    {
        foreach ($report->files as $file) {
            foreach ($file->results as $result) {
                $output->write($this->line($file->path, $result));
            }
        }

        foreach ($report->problems as $problem) {
            $output->writeError(($problem->path === null ? '' : "{$problem->path}: ") . "{$problem->message}\n");
        }
        $assumed = $report->assumedUndeclared();
        if ($assumed !== []) {
            $output->write('Assumed that no code outside the analysed files declares: ' . implode('(), ', $assumed) . "().\n");
        }
        if ($report->results() !== []) {
            $output->write($this->summary($report));
        }
    }

    /**
     * Counts the outcomes.
     *
     * @param ReportData $report Report with results.
     * @return string One line.
     */
    private function summary(ReportData $report): string
    {
        $counts = array_map(static fn (VerificationStatus $status): string => "{$report->count($status)} {$status->value}", VerificationStatus::cases());

        return 'Declarations: ' . count($report->results()) . ' (' . implode(', ', $counts) . '). Problems: ' . count($report->problems) . ".\n";
    }

    /**
     * Formats one result, naming the line inside the declaration that it is about.
     *
     * @param string $path File declaring it.
     * @param VerificationResult $result Result to format.
     * @return string One line, and an indented one for a counterexample.
     */
    private function line(string $path, VerificationResult $result): string
    {
        $cause = $result->causeLine === null || $result->causeLine === $result->line ? '' : " (line {$result->causeLine})";
        $inputs = implode(', ', array_map(static fn (string $name, string $value): string => "{$name} = {$value}", array_keys($result->inputs), $result->inputs));
        $counterexample = match (true) {
            $result->counterexample === null => '',
            $inputs === '' => "  {$result->counterexample}\n",
            $result->kind === CounterexampleKind::Reachable => "  Counterexample: {$inputs}\n",
            default => "  Not excluded by the proof, and possibly never reached: {$inputs}\n",
        };

        return "{$path}:{$result->line} {$result->declaration()} [{$result->status->value}] {$result->message}{$cause}\n{$counterexample}";
    }
}
