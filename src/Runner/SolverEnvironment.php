<?php

declare(strict_types=1);

namespace PHPVerify\Runner;

use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Project\Data\VerifiedDeclarationData;
use PHPVerify\Project\Data\VerifiedFileData;
use PHPVerify\Project\Data\VerifiedProjectData;
use PHPVerify\Runner\Data\ProblemData;
use PHPVerify\Solver\MemoizingSolver;
use PHPVerify\Solver\RecordingSolver;
use PHPVerify\Solver\Solver;
use PHPVerify\Solver\SolverFailureLog;
use PHPVerify\Solver\SolverStatus;
use PHPVerify\Solver\Z3Solver;
use PHPVerify\VerificationStatus;

/**
 * The Z3 executable of the environment, named by `PHPVERIFY_Z3` or found as `z3` on the PATH.
 */
final readonly class SolverEnvironment
{
    private string $binary;

    private SolverFailureLog $failures;

    public function __construct()
    {
        $this->failures = new SolverFailureLog();
        $this->binary = getenv('PHPVERIFY_Z3') ?: 'z3';
    }

    /**
     * Creates a solver running the executable, whose failures failure() reports.
     *
     * @param int $timeoutSeconds Seconds for each query.
     * @return Solver Solver.
     */
    public function solver(int $timeoutSeconds = 10): Solver
    {
        return new MemoizingSolver(new RecordingSolver(new Z3Solver($this->binary, $timeoutSeconds), $this->failures));
    }

    /**
     * Forgets the failures of an earlier run.
     */
    public function begin(): void
    {
        $this->failures->take();
    }

    /**
     * Explains that the executable failed on some queries since the last call, which left results open that a working one may decide.
     *
     * @param string $consequence What the failures affect.
     * @return ProblemData|null Problem, or null without a failure.
     */
    public function failure(string $consequence): ?ProblemData
    {
        [$count, $reason] = $this->failures->take();
        $queries = $count === 1 ? '1 query' : "{$count} queries";

        return $count === 0
            ? null
            : new ProblemData("The Z3 executable \"{$this->binary}\" failed on {$queries}, so {$consequence}: {$this->reason($reason)}. Check it, or set the environment variable PHPVERIFY_Z3 to the path of another one.");
    }

    /**
     * Explains that a project could not be verified because the executable does not start or answer a trivial query.
     *
     * Without a working solver every declaration is unknown, so it is tried once more only when all of them are.
     *
     * @param VerifiedProjectData $project Verified project.
     * @return ProblemData|null Problem, or null when the solver is not the cause.
     */
    public function problem(VerifiedProjectData $project): ?ProblemData
    {
        $declarations = array_merge(...array_map(static fn (VerifiedFileData $file): array => $file->declarations, $project->files));
        $decided = array_filter($declarations, static fn (VerifiedDeclarationData $declaration): bool => $declaration->result->status !== VerificationStatus::Unknown);

        if ($declarations === [] || $decided !== []) {
            return null;
        }
        $solver = new Z3Solver($this->binary);
        if (!$solver->starts()) {
            return new ProblemData("Cannot start the Z3 executable \"{$this->binary}\", so nothing was verified. Install Z3 (https://github.com/Z3Prover/z3) so that z3 is on the PATH, or set the environment variable PHPVERIFY_Z3 to its path.");
        }
        $answer = $solver->check([], SmtBuilder::true());

        return $answer->status === SolverStatus::Satisfiable
            ? null
            : new ProblemData("The Z3 executable \"{$this->binary}\" does not work, so nothing was verified: {$this->reason($answer->diagnostic ?? '')}. Check it, or set the environment variable PHPVERIFY_Z3 to the path of another one.");
    }

    /**
     * Words what the executable reported.
     *
     * @param string $diagnostic Reported text, possibly empty.
     * @return string Reason without surrounding punctuation.
     */
    private function reason(string $diagnostic): string
    {
        return trim($diagnostic, ": \n\r") ?: 'it gives no answer';
    }
}
