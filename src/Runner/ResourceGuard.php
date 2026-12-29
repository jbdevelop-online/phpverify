<?php

declare(strict_types=1);

namespace PHPVerify\Runner;

use Closure;
use PHPVerify\Runner\Data\ProblemData;
use PHPVerify\VerificationStatus;

/**
 * Lets a run that exceeds PHP's memory or time limit end with a report and its exit code, although PHP cannot catch that error.
 */
final class ResourceGuard
{
    /** Memory added to the limit for writing the report, in bytes. */
    private const int RESERVE = 16 * 1024 * 1024;

    /**
     * Share of memory_limit at which PHP may kill the process, in percent.
     *
     * PHP raises its error only between calls, so while it splits a large file into tokens it may reach twice the limit,
     * its default share, and then ends the process without a report.
     */
    private const string KILLED_AT = '400';

    /** Setting of that share, which PHP leaves empty unless the host chooses one. */
    private const string KILL_SETTING = 'memory_hard_limit_percent';

    /** @var Closure(ProblemData): void|null */
    private ?Closure $report = null;

    /**
     * Does work under the guard.
     *
     * @template T
     * @param Closure(): T $work Work to do.
     * @param Closure(ProblemData): void $report Reports the problem when a limit ends the process.
     * @return T Result of the work.
     */
    public function during(Closure $work, Closure $report): mixed
    {
        $display = ini_get('display_errors');
        if (PHP_SAPI === 'cli' && in_array(strtolower((string) $display), ['1', 'on', 'stdout'], true)) {
            ini_set('display_errors', 'stderr');
        }
        $isDefault = ini_get(self::KILL_SETTING) === '';
        if ($isDefault) {
            ini_set(self::KILL_SETTING, self::KILLED_AT);
        }
        $this->report = $report;
        register_shutdown_function($this->end(...));
        try {
            return $work();
        } finally {
            $this->report = null;
            ini_set('display_errors', (string) $display);
            if ($isDefault) {
                ini_restore(self::KILL_SETTING);
            }
        }
    }

    /**
     * Reports the error that ended the process while the work was being done.
     */
    private function end(): void
    {
        $report = $this->report;
        $message = error_get_last()['message'] ?? '';
        $limit = match (true) {
            str_starts_with($message, 'Allowed memory size') => 'memory_limit',
            str_starts_with($message, 'Maximum execution time') => 'max_execution_time',
            default => null,
        };
        if ($report === null || $limit === null) {
            return;
        }
        $value = (string) ini_get($limit);
        ini_set('memory_limit', (string) (memory_get_usage(true) + self::RESERVE));
        $report(new ProblemData("PHP stopped the run at its {$limit} of {$value}, so nothing was established. Raise it, for example with php -d {$limit}=" . ($limit === 'memory_limit' ? '2G' : '0') . '.'));

        exit(VerificationStatus::Unknown->exitCode());
    }
}
