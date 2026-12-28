<?php

declare(strict_types=1);

namespace PHPVerify\Runner;

use PHPVerify\Project\Data\VerifiedDeclarationData;
use PHPVerify\Project\Data\VerifiedFileData;
use PHPVerify\Project\Data\VerifiedProjectData;
use PHPVerify\Runner\Data\ProblemData;
use PHPVerify\Solver\Z3Solver;
use PHPVerify\VerificationStatus;

/**
 * The Z3 executable of the environment, named by `PHPVERIFY_Z3` or found as `z3` on the PATH.
 */
final readonly class SolverEnvironment
{
    private string $binary;

    public function __construct()
    {
        $this->binary = getenv('PHPVERIFY_Z3') ?: 'z3';
    }

    /**
     * Creates a solver running the executable.
     *
     * @param int $timeoutSeconds Seconds for each query.
     * @return Z3Solver Solver.
     */
    public function solver(int $timeoutSeconds = 10): Z3Solver
    {
        return new Z3Solver($this->binary, $timeoutSeconds);
    }

    /**
     * Explains that a project could not be verified because the executable does not start.
     *
     * Without a solver every declaration is unknown, so it is started once more only when all of them are.
     *
     * @param VerifiedProjectData $project Verified project.
     * @return ProblemData|null Problem, or null when the solver is not the cause.
     */
    public function problem(VerifiedProjectData $project): ?ProblemData
    {
        $declarations = array_merge(...array_map(static fn (VerifiedFileData $file): array => $file->declarations, $project->files));
        $decided = array_filter($declarations, static fn (VerifiedDeclarationData $declaration): bool => $declaration->result->status !== VerificationStatus::Unknown);

        return $declarations === [] || $decided !== [] || $this->solver()->starts()
            ? null
            : new ProblemData("Cannot start the Z3 executable \"{$this->binary}\", so nothing was verified. Install Z3 (https://github.com/Z3Prover/z3) so that z3 is on the PATH, or set the environment variable PHPVERIFY_Z3 to its path.");
    }
}
