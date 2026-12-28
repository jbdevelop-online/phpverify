<?php

declare(strict_types=1);

namespace PHPVerify\Verification;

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
     * @return ObligationViolationData|null First violation, or null when every obligation holds.
     */
    public function firstViolation(array $symbols, string $precondition, ProofObligationCollector $obligations): ?ObligationViolationData
    {
        foreach (ObligationEnum::cases() as $obligation) {
            $violation = $this->check($symbols, $precondition, $obligation, $obligations);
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
     * @return ObligationViolationData|null Violation, or null when no condition is reachable.
     */
    private function check(array $symbols, string $precondition, ObligationEnum $obligation, ProofObligationCollector $obligations): ?ObligationViolationData
    {
        $conditions = $obligations->conditions($obligation);
        if ($conditions === []) {
            return null;
        }

        $result = $this->solver->check($symbols, SmtBuilder::and($precondition, SmtBuilder::or(...$conditions)));

        return match ($result->status) {
            SolverStatus::Unsatisfiable => null,
            SolverStatus::Satisfiable => $this->violation($symbols, $precondition, $obligation, $obligations, $result),
            SolverStatus::Unknown => new ObligationViolationData($obligation, $result),
        };
    }

    /**
     * Names the first subject whose own violation is reachable by halving the candidates, which takes at most the binary
     * logarithm of their number of further queries. The first undecided query ends the search without a name.
     *
     * @param array<string, string> $symbols Solver constant mapped to its SMT sort.
     * @param string $precondition SMT precondition.
     * @param ObligationEnum $obligation Violated property.
     * @param ProofObligationCollector $obligations Collected violation conditions.
     * @param SolverResult $result Outcome showing that some condition is reachable.
     * @return ObligationViolationData Violation, naming its subject when every condition has one and it is identified.
     */
    private function violation(array $symbols, string $precondition, ObligationEnum $obligation, ProofObligationCollector $obligations, SolverResult $result): ObligationViolationData
    {
        $unnamed = new ObligationViolationData($obligation, $result);
        $subjects = $obligations->subjects($obligation);
        if (array_sum(array_map(count(...), $subjects)) !== count($obligations->conditions($obligation))) {
            return $unnamed;
        }

        while (count($subjects) > 1) {
            $first = array_slice($subjects, 0, intdiv(count($subjects), 2), true);
            $check = $this->solver->check($symbols, SmtBuilder::and($precondition, SmtBuilder::or(...array_merge(...array_values($first)))));
            if ($check->status === SolverStatus::Unknown) {
                return $unnamed;
            }
            [$subjects, $result] = $check->status === SolverStatus::Satisfiable ? [$first, $check] : [array_slice($subjects, count($first), null, true), $result];
        }

        return new ObligationViolationData($obligation, $result, (string) array_key_first($subjects));
    }
}
