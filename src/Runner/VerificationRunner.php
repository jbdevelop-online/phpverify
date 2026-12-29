<?php

declare(strict_types=1);

namespace PHPVerify\Runner;

use PHPVerify\Generation\ReachableViolationFinder;
use PHPVerify\Project\Data\FileResultData;
use PHPVerify\Project\Data\VerifiedFileData;
use PHPVerify\Runner\Data\ProblemData;
use PHPVerify\Runner\Data\ProjectRunData;
use PHPVerify\Runner\Data\ReportData;
use PHPVerify\Runner\Data\RunRequestData;
use PHPVerify\Runner\Enum\ReportFormat;
use PHPVerify\Runner\Exception\ConfigurationException;
use PHPVerify\Runner\Output\ReportOutputInterface;
use PHPVerify\SourceVerifier;
use Throwable;

/**
 * Runs a verification from source discovery to the report; every entry point uses it.
 */
final readonly class VerificationRunner
{
    private SourceVerifier $verifier;

    private ?SolverEnvironment $solver;

    /**
     * @param SourceVerifier|null $verifier Source verifier; null uses the Z3 executable named by `PHPVERIFY_Z3`, or `z3`.
     * @param ConfigurationLoader $configurations Reads the configuration.
     * @param SourceFinder $sources Finds the source files.
     * @param SolverEnvironment|null $solver Z3 executable that $verifier uses, to report when it cannot start; null when it uses another solver.
     * @param ProjectEvidenceFinder $functions Finds the functions that other code of the project declares.
     * @param ResourceGuard $guard Reports a run that PHP stops.
     */
    public function __construct(
        ?SourceVerifier $verifier = null,
        private ConfigurationLoader $configurations = new ConfigurationLoader(),
        private SourceFinder $sources = new SourceFinder(),
        ?SolverEnvironment $solver = null,
        private ProjectEvidenceFinder $functions = new ProjectEvidenceFinder(),
        private ResourceGuard $guard = new ResourceGuard(),
    ) {
        $this->solver = $verifier === null ? $solver ?? new SolverEnvironment() : $solver;
        $this->verifier = $verifier ?? new SourceVerifier($this->solver->solver());
    }

    /**
     * Verifies what the request selects and writes the report in its format.
     *
     * @param RunRequestData $request Options of the run.
     * @param ReportOutputInterface $output Receives the report.
     * @return int Exit code: 0 verified, 1 disproved, 2 unknown or incomplete.
     */
    public function run(RunRequestData $request, ReportOutputInterface $output): int
    {
        $format = ReportFormat::tryFrom($request->format);
        $reporter = ($format ?? ReportFormat::Text)->reporter();
        $report = $format === null
            ? new ReportData([], [ReportFormat::unknown($request->format)])
            : $this->guard->during(fn (): ReportData => $this->verify($request), static fn (ProblemData $problem) => $reporter->report(new ReportData([], [$problem]), $output));
        $reporter->report($report, $output);

        return $report->status()->exitCode();
    }

    /**
     * Verifies what the request selects.
     *
     * @param RunRequestData $request Options of the run; its format is not used.
     * @return ReportData Results, and problems for whatever could not be analysed.
     */
    public function verify(RunRequestData $request): ReportData
    {
        $run = $this->project($request);

        if ($run->project === null) {
            return new ReportData([], $run->problems);
        }
        $project = $this->solver === null ? $run->project : ReachableViolationFinder::create($this->verifier, $this->solver->solver())->refine($run->project);
        $failure = $this->solver?->failure('the verification is incomplete');

        return new ReportData(
            array_map(static fn (VerifiedFileData $file): FileResultData => $file->results(), $project->files),
            $failure === null ? $run->problems : [...$run->problems, $failure],
            ...$project->scope->foreignWrites()->concerned(),
            extending: $project->scope->classes()->hierarchy()->hindering(),
        );
    }

    /**
     * Verifies what the request selects and keeps the declarations for further use.
     *
     * @param RunRequestData $request Options of the run; its format is not used.
     * @return ProjectRunData Verified project, and problems for whatever could not be analysed.
     */
    public function project(RunRequestData $request): ProjectRunData
    {
        try {
            $configuration = $this->configurations->load($request);
            $this->solver?->begin($configuration->cache === null ? null : (new PathResolver($request->workingDirectory))->absolute($configuration->cache));
        } catch (ConfigurationException $exception) {
            return new ProjectRunData(null, [new ProblemData($exception->getMessage())]);
        }

        $selection = $this->sources->find($configuration, $request->workingDirectory);
        try {
            $source = $this->verifier->read($selection->files);
            $functions = $this->functions->find($source, $configuration, $request->workingDirectory);
            $project = $this->verifier->verifiedSource($source, $selection->problems === [] ? $functions : $functions->lacking('a selected path cannot be read'));
        } catch (Throwable $exception) {
            return new ProjectRunData(null, [...$selection->problems, new ProblemData("Verification failed: {$exception->getMessage()}")]);
        }

        $unparsed = array_values(array_filter($project->files, static fn (VerifiedFileData $file): bool => $file->error !== null));
        $problems = [...$selection->problems, ...array_map(static fn (VerifiedFileData $file): ProblemData => new ProblemData((string) $file->error, $file->path), $unparsed)];
        if (array_filter($project->files, static fn (VerifiedFileData $file): bool => $file->declarations !== []) === []) {
            $problems[] = new ProblemData('No annotated functions or methods found.');
        }
        $unsolved = $this->solver?->problem($project);
        if ($unsolved !== null) {
            return new ProjectRunData(null, [...$problems, $unsolved]);
        }

        $failure = $this->solver?->failure('the verification is incomplete');

        return new ProjectRunData($project, $failure === null ? $problems : [...$problems, $failure]);
    }
}
