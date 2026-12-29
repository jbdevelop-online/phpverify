<?php

declare(strict_types=1);

namespace PHPVerify\Verification;

use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Data\OperationData;
use PHPVerify\Analysis\Enum\ObligationEnum;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\CounterexampleKind;
use PHPVerify\Solver\Solver;
use PHPVerify\Solver\SolverResult;
use PHPVerify\Solver\SolverStatus;
use PHPVerify\Verification\Data\ExplorationData;
use PHPVerify\Verification\Data\ObligationViolationData;
use PHPVerify\VerificationResult;
use PHPVerify\VerificationStatus;

/**
 * Turns what the solver decided about a function into its result: the status, the explanation and the counterexample.
 */
final readonly class ResultWriter
{
    /**
     * @param Solver $solver Evaluates the inputs of counterexamples.
     * @param ObligationChecker $obligations Identifies which of several conditions is violated.
     */
    public function __construct(private Solver $solver, private ObligationChecker $obligations) {}

    /**
     * Creates a result without a counterexample.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Verified function.
     * @param VerificationStatus $status Outcome.
     * @param string $message Human-readable explanation.
     * @param int|null $causeLine Line of the unsupported statement, when known.
     * @return VerificationResult Result naming the function and its line.
     */
    public static function result(Stmt\Function_|Stmt\ClassMethod $function, VerificationStatus $status, string $message, ?int $causeLine = null): VerificationResult
    {
        $name = $function instanceof Stmt\Function_ ? $function->namespacedName ?? $function->name : $function->name;

        return new VerificationResult($name->toString(), $function->getStartLine(), $status, $message, causeLine: $causeLine);
    }

    /**
     * Explains that a property could not be established.
     *
     * @param ObligationEnum $obligation Property.
     * @param string|null $subject What it concerns, when known.
     * @param OperationData|null $operation Operation it concerns, when known.
     * @param string $diagnostic Diagnostic of an undecided query, or the empty string.
     * @param string $hint Guarantees that were missing, as sentences preceded by a space, or the empty string.
     * @return string Explanation, advising how to exclude the operation unless missing guarantees may be the reason.
     */
    public static function unestablished(ObligationEnum $obligation, ?string $subject = null, ?OperationData $operation = null, string $diagnostic = '', string $hint = ''): string
    {
        $about = $subject === null ? '' : ": {$subject}";
        $explanation = $operation === null ? '' : " {$operation->explanation()}" . ($hint === '' ? ' Exclude this with a precondition or an earlier test.' : '');

        return rtrim("Cannot establish {$obligation->description()}{$about}.{$explanation} {$diagnostic}") . $hint;
    }

    /**
     * Reports an obligation that could not be established as unknown.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Verified function.
     * @param ObligationViolationData $violation Unestablished obligation.
     * @param ExplorationData $exploration Explored function.
     * @param string $hint Guarantees that were missing, or the empty string.
     * @return VerificationResult Unknown result with the solver's counterexample.
     */
    public function violated(Stmt\Function_|Stmt\ClassMethod $function, ObligationViolationData $violation, ExplorationData $exploration, string $hint): VerificationResult
    {
        $message = self::unestablished($violation->obligation, $violation->subject, $violation->operation, (string) $violation->result->diagnostic, $hint);
        $result = self::result($function, VerificationStatus::Unknown, $message, $violation->line);

        return $violation->condition === null ? $result : $this->explained($result, $violation->result, $exploration, $violation->condition);
    }

    /**
     * Reports a part of the contract that some execution certainly violates.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Verified function.
     * @param string $part Violated part.
     * @param SolverResult $check Satisfiable outcome for the violation.
     * @param ExplorationData $exploration Explored function whose paths are exact, restricted to inputs PHP treats as modelled.
     * @param string $violation Boolean SMT condition of the violation.
     * @return VerificationResult Disproved result with the solver's counterexample.
     */
    public function disproved(Stmt\Function_|Stmt\ClassMethod $function, string $part, SolverResult $check, ExplorationData $exploration, string $violation): VerificationResult
    {
        $clause = $violation === $exploration->violation() ? $this->violatedClause($exploration) : null;
        $result = self::result($function, VerificationStatus::Disproved, ucfirst($part) . ' violated.' . ($clause === null ? '' : " It is {$clause}."));

        return $this->explained($result, $check, $exploration, $violation);
    }

    /**
     * Converts the postcondition check into a result.
     *
     * A violation found while the paths approximate the executions is only a candidate, since the callees may never
     * return the values it uses and the loop may never reach the state it uses, so it is unknown rather than disproved.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Verified function.
     * @param SolverResult $check Solver outcome for the violation of the postconditions.
     * @param ExplorationData $exploration Explored function.
     * @param string $hint Guarantees that were missing, or the empty string.
     * @return VerificationResult Verified, disproved or unknown result.
     */
    public function decided(Stmt\Function_|Stmt\ClassMethod $function, SolverResult $check, ExplorationData $exploration, string $hint): VerificationResult
    {
        if ($check->status !== SolverStatus::Satisfiable) {
            return $check->status === SolverStatus::Unsatisfiable
                ? self::result($function, VerificationStatus::Verified, 'All postconditions hold within the supported model.')
                : self::result($function, VerificationStatus::Unknown, 'Solver could not decide. ' . $check->diagnostic);
        }
        if ($exploration->abstractions === []) {
            return $this->disproved($function, 'postcondition', $check, $exploration, $exploration->violation());
        }
        $clause = $this->violatedClause($exploration);
        $abstractions = array_map(static fn (AbstractionEnum $abstraction): string => $abstraction->description(), $exploration->abstractions);
        $result = self::result($function, VerificationStatus::Unknown, 'Postconditions do not follow from ' . implode(' and ', $abstractions) . '.' . ($clause === null ? '' : " Not established: {$clause}.") . $hint);

        return $this->explained($result, $check, $exploration, $exploration->violation());
    }

    /**
     * Adds a counterexample: the solver's model, the inputs as PHP values, and whether they certainly lead to the violation.
     *
     * @param VerificationResult $result Result.
     * @param SolverResult $check Outcome with the model.
     * @param ExplorationData $exploration Explored function.
     * @param string $violation Boolean SMT condition of the counterexample.
     * @return VerificationResult Same result with the counterexample.
     */
    private function explained(VerificationResult $result, SolverResult $check, ExplorationData $exploration, string $violation): VerificationResult
    {
        return $result->withCounterexample(
            $check->model,
            (new CounterexampleReader($this->solver))->read($exploration, $violation),
            $exploration->abstractions === [] ? CounterexampleKind::Reachable : CounterexampleKind::Symbolic,
        );
    }

    /**
     * Finds the first of several postconditions that a return may violate.
     *
     * @param ExplorationData $exploration Explored function.
     * @return string|null Postcondition as written, or null when there is only one or none is identified.
     */
    private function violatedClause(ExplorationData $exploration): ?string
    {
        $violations = [];
        foreach ($exploration->returns as $return) {
            foreach ($return->clauses as $clause => $term) {
                $violations[$clause][] = SmtBuilder::and($return->point->path, SmtBuilder::not($term));
            }
        }
        $found = count($violations) < 2 ? null : $this->obligations->firstReachable($exploration->symbols, $exploration->precondition, $violations);

        return $found === null ? null : (string) $found[0];
    }
}
