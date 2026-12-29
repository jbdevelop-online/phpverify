<?php

declare(strict_types=1);

namespace PHPVerify\Runner\Report;

use PHPVerify\Contract\FunctionNameResolver;
use PHPVerify\VerificationResult;
use PHPVerify\VerificationStatus;

/**
 * States in one line of a text report what its decided results assume.
 */
final readonly class AssumptionLine
{
    /**
     * Writes the line.
     *
     * @param list<VerificationResult> $results Results of the report.
     * @return string Line, or an empty string when no verified or disproved declaration assumes anything.
     */
    public static function of(array $results): string
    {
        $decided = array_filter($results, static fn (VerificationResult $result): bool => $result->status !== VerificationStatus::Unknown);
        $assumed = FunctionNameResolver::distinct(array_merge(...array_map(static fn (VerificationResult $result): array => $result->assumedUndeclared, array_values($decided))));

        return $assumed === [] ? '' : 'Assumed that no code outside the analysed files declares: ' . implode('(), ', $assumed) . "().\n";
    }
}
