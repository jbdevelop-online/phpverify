<?php

declare(strict_types=1);

namespace PHPVerify\Verification;

use PHPVerify\Analysis\Data\OperationData;
use PHPVerify\Analysis\Enum\ObligationEnum;
use PHPVerify\Analysis\Execution\ProofObligationCollector;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Solver\Solver;
use PHPVerify\Solver\SolverResult;
use PHPVerify\Solver\SolverStatus;
use PHPVerify\Verification\Data\ObligationViolationData;

/**
 * Checks collected proof obligations with a solver.
 */
class ObligationChecker
{
    /**
     * @param Solver $solver Decides satisfiability of violation conditions.
     */
    public function __construct(private readonly Solver $solver) {}

    /**
     * Finds the first property, in obligation order, whose violation is reachable or undecided.
     *
     * @param array<string, string> $symbols Solver constant mapped to its SMT sort.
     * @param string $precondition SMT precondition including parameter domains.
     * @param ProofObligationCollector $obligations Collected violation conditions.
     * @param list<OperationData> $operations Operations that operation safety concerns, in evaluation order.
     * @return ObligationViolationData|null First violation, or null when every obligation holds.
     */
    public function firstViolation(array $symbols, string $precondition, ProofObligationCollector $obligations, array $operations = []): ?ObligationViolationData
    {
        foreach (ObligationEnum::cases() as $obligation) {
            $violation = $this->check($symbols, $precondition, $obligation, $obligations, $operations);
            if ($violation !== null) {
                return $violation;
            }
        }

        return null;
    }

    /**
     * Checks one property's violation conditions.
     *
     * @param array<string, string> $symbols Solver constant mapped to its SMT sort.
     * @param string $precondition SMT precondition.
     * @param ObligationEnum $obligation Property being checked.
     * @param ProofObligationCollector $obligations Collected violation conditions.
     * @param list<OperationData> $operations Operations that operation safety concerns.
     * @return ObligationViolationData|null Violation, or null when no condition is reachable.
     */
    private function check(array $symbols, string $precondition, ObligationEnum $obligation, ProofObligationCollector $obligations, array $operations): ?ObligationViolationData
    {
        $conditions = $obligations->conditions($obligation);
        if ($conditions === []) {
            return null;
        }

        $result = $this->solver->check($symbols, SmtBuilder::and($precondition, SmtBuilder::or(...$conditions)));

        return match ($result->status) {
            SolverStatus::Unsatisfiable => null,
            SolverStatus::Satisfiable => $this->violation($symbols, $precondition, $obligation, $obligations, $operations, $result),
            SolverStatus::Unknown => new ObligationViolationData($obligation, $result),
        };
    }

    /**
     * Names what is violated: the first subject, the first operation or the first line with a reachable violation.
     *
     * @param array<string, string> $symbols Solver constant mapped to its SMT sort.
     * @param string $precondition SMT precondition.
     * @param ObligationEnum $obligation Violated property.
     * @param ProofObligationCollector $obligations Collected violation conditions.
     * @param list<OperationData> $operations Operations that operation safety concerns.
     * @param SolverResult $result Outcome showing that some condition is reachable.
     * @return ObligationViolationData Violation, naming these as far as every condition has them and they are identified.
     */
    private function violation(array $symbols, string $precondition, ObligationEnum $obligation, ProofObligationCollector $obligations, array $operations, SolverResult $result): ObligationViolationData
    {
        $conditions = $obligations->conditions($obligation);
        if ($obligation === ObligationEnum::IntegerSafety && $operations !== []) {
            $found = $this->firstReachable($symbols, $precondition, array_map(static fn (OperationData $operation): array => [$operation->violation()], $operations));
            if ($found !== null) {
                $operation = $operations[$found[0]];

                return new ObligationViolationData($obligation, $found[1], line: $operation->line(), operation: $operation, condition: $operation->violation());
            }
        }
        foreach ([$obligations->subjects($obligation), $obligations->lines($obligation)] as $kind => $candidates) {
            $found = array_sum(array_map(count(...), $candidates)) === count($conditions) ? $this->firstReachable($symbols, $precondition, $candidates, $result) : null;
            if ($found !== null) {
                return new ObligationViolationData($obligation, $found[1], $kind === 0 ? (string) $found[0] : null, $kind === 0 ? null : (int) $found[0], condition: SmtBuilder::or(...$candidates[$found[0]]));
            }
        }

        return new ObligationViolationData($obligation, $result, condition: SmtBuilder::or(...$conditions));
    }

    /**
     * Finds the first candidate with a reachable condition by halving the candidates, which takes at most the binary
     * logarithm of their number of further queries. The first undecided query ends the search.
     *
     * @param array<string, string> $symbols Solver constant mapped to its SMT sort.
     * @param string $precondition SMT precondition.
     * @param array<int|string, list<string>> $candidates Boolean SMT conditions by candidate, in order.
     * @param SolverResult|null $result Outcome showing that some condition is reachable; null asks for it first.
     * @return array{int|string, SolverResult}|null Candidate and the outcome showing that a condition of it is reachable, or null when it is not identified.
     */
    public function firstReachable(array $symbols, string $precondition, array $candidates, ?SolverResult $result = null): ?array
    {
        $check = fn (array $some): SolverResult => $this->solver->check($symbols, SmtBuilder::and($precondition, SmtBuilder::or(...array_merge(...array_values($some)))));
        $result ??= $check($candidates);
        if ($candidates === [] || $result->status !== SolverStatus::Satisfiable) {
            return null;
        }
        while (count($candidates) > 1) {
            $first = array_slice($candidates, 0, intdiv(count($candidates), 2), true);
            $half = $check($first);
            if ($half->status === SolverStatus::Unknown) {
                return null;
            }
            [$candidates, $result] = $half->status === SolverStatus::Satisfiable ? [$first, $half] : [array_slice($candidates, count($first), null, true), $result];
        }

        return [array_key_first($candidates), $result];
    }
}
