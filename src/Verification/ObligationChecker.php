<?php

declare(strict_types=1);

namespace PHPVerify\Verification;

use PHPVerify\Analysis\Enum\ObligationEnum;
use PHPVerify\Analysis\Execution\ProofObligationCollector;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Solver\Solver;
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
            SolverStatus::Satisfiable => $this->violatedSubject($symbols, $precondition, $obligation, $obligations) ?? new ObligationViolationData($obligation, $result),
            SolverStatus::Unknown => new ObligationViolationData($obligation, $result),
        };
    }

    /**
     * Finds the first subject whose own violation is reachable, so that a violated property can name it.
     *
     * @param array<string, string> $symbols Solver constant mapped to its SMT sort.
     * @param string $precondition SMT precondition.
     * @param ObligationEnum $obligation Violated property.
     * @param ProofObligationCollector $obligations Collected violation conditions.
     * @return ObligationViolationData|null Violation naming its subject, or null when none is identified.
     */
    private function violatedSubject(array $symbols, string $precondition, ObligationEnum $obligation, ProofObligationCollector $obligations): ?ObligationViolationData
    {
        foreach ($obligations->subjects($obligation) as $subject => $conditions) {
            $result = $this->solver->check($symbols, SmtBuilder::and($precondition, SmtBuilder::or(...$conditions)));
            if ($result->status === SolverStatus::Satisfiable) {
                return new ObligationViolationData($obligation, $result, (string) $subject);
            }
        }

        return null;
    }
}
