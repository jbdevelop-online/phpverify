<?php

declare(strict_types=1);

namespace PHPVerify\Generation;

use PhpParser\Node\Stmt;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\TypeInterface;
use PHPVerify\Contract\ContractReader;
use PHPVerify\Generation\Data\InputData;
use PHPVerify\Generation\Data\MaterialData;
use PHPVerify\Generation\Data\ObservedValueData;
use PHPVerify\Generation\Data\OutcomeCoverageData;
use PHPVerify\Generation\Data\SkippedInputData;
use PHPVerify\Generation\Data\TestCaseData;
use PHPVerify\Generation\Data\TestPlanData;
use PHPVerify\Generation\Exception\GenerationLimitException;
use PHPVerify\Generation\Exception\UnestablishedException;
use PHPVerify\Generation\Expectation\ReturnExpectation;
use PHPVerify\Generation\Expectation\ThrowExpectation;
use PHPVerify\Generation\Policy\CandidateValuePolicy;
use PHPVerify\Generation\Policy\GenerationLimitsPolicy;
use PHPVerify\Project\Data\VerifiedDeclarationData;
use PHPVerify\Project\Data\VerifiedProjectData;
use PHPVerify\Solver\Solver;
use PHPVerify\SourceVerifier;
use PHPVerify\Verification\Data\ExplorationData;
use PHPVerify\Verification\Data\ReturnPathData;
use PHPVerify\VerificationStatus;

/**
 * Plans the test cases of verified declarations.
 */
final readonly class TestPlanner
{
    /**
     * @param SourceVerifier $verifier Explores verified declarations.
     * @param GenerationSolver $solver Solver whose limits apply to each declaration: once to the objects it needs, once to the states method calls bring them into, once to its inputs, once to its outcomes and once to the state after its calls.
     * @param LiteralReader $literals Reads the literals of declarations.
     * @param ObjectBuilder $objects Builds the objects inputs need.
     * @param InputGenerator $inputs Selects inputs.
     * @param ExpectationOracle $oracle Establishes outcomes.
     * @param RepetitionGuard $repetitions Rejects inputs a loop may take too long for.
     * @param StateProber $states Finds what can be observed after a call.
     * @param GenerationLimitsPolicy $limits Bounds of these observations.
     */
    public function __construct(
        private SourceVerifier $verifier,
        private GenerationSolver $solver,
        private LiteralReader $literals,
        private ObjectBuilder $objects,
        private InputGenerator $inputs,
        private ExpectationOracle $oracle,
        private RepetitionGuard $repetitions,
        private StateProber $states,
        private GenerationLimitsPolicy $limits,
    ) {}

    /**
     * Creates a planner of the default services.
     *
     * @param SourceVerifier $verifier Explores verified declarations.
     * @param Solver $solver Decides the queries of generation.
     * @param GenerationLimitsPolicy $limits Limits per declaration.
     * @param CandidateValuePolicy $candidates Values to try.
     * @param ContractReader|null $contracts Reads contracts; null parses them for the running PHP version.
     * @return self Planner.
     */
    public static function create(
        SourceVerifier $verifier,
        Solver $solver,
        GenerationLimitsPolicy $limits = new GenerationLimitsPolicy(),
        CandidateValuePolicy $candidates = new CandidateValuePolicy(),
        ?ContractReader $contracts = null,
    ): self {
        $bounded = new GenerationSolver($solver, $limits);
        $contracts ??= new ContractReader((new ParserFactory())->createForHostVersion());
        $literals = new LiteralReader($contracts, $limits);
        $inputs = new InputGenerator($bounded, $limits, $candidates, new WitnessFinder($bounded, $candidates, new SmallestValueProposer($bounded, $limits)));
        $repetitions = new RepetitionGuard($limits);

        return new self($verifier, $bounded, $literals, ObjectBuilder::create($verifier, $bounded, $limits, $contracts, $literals, $inputs), $inputs, new ExpectationOracle(new ValueEstablisher(new ValueProposer($bounded, $limits))), $repetitions, new StateProber($verifier, $contracts, $repetitions, $limits), $limits);
    }

    /**
     * Plans the test cases of a declaration.
     *
     * @param VerifiedDeclarationData $declaration Declaration of $project.
     * @param VerifiedProjectData $project Verified project.
     * @return TestPlanData Cases, and the reasons for everything left out.
     */
    public function plan(VerifiedDeclarationData $declaration, VerifiedProjectData $project): TestPlanData
    {
        $obstacle = $this->obstacle($declaration);
        if ($obstacle !== null) {
            return new TestPlanData($declaration, notes: [$obstacle], decided: $declaration->result->status === VerificationStatus::Verified);
        }
        $cases = $skipped = [];
        $material = null;
        $this->solver->begin();
        try {
            $exploration = $this->verifier->explore($declaration, $project);
            $material = $this->objects->build(
                array_values(array_map(static fn (ExpressionData $parameter): TypeInterface => $parameter->sort, $exploration->signature->parameters)),
                $this->literals->read($declaration->function, $project->scope->classes()),
                $project,
                $declaration->function,
            );
            $material = $this->withVisibleChanges($material, $exploration, $declaration, $project);
            $this->solver->proceed();
            $selection = $this->inputs->generate($exploration, $material);
            $extended = $this->objects->extend($material, $exploration, $selection->missed, $project, $declaration->function, $selection->missedDecisions);
            if ($extended !== $material) {
                $material = $extended;
                $this->solver->proceed();
                $selection = $this->inputs->generate($exploration, $material);
            }
        } catch (UnsupportedException $exception) {
            return new TestPlanData($declaration, notes: [$exception->getMessage()], decided: ($material === null || $material->complete) && $this->solver->hasDecided());
        }
        $this->solver->proceed();
        $ended = [];
        foreach ($selection->inputs as $input) {
            try {
                $this->repetitions->admit($declaration->function, $input->values, $project);
                $ended[] = new TestCaseData($input, $this->oracle->expect($exploration, $input));
            } catch (UnestablishedException|GenerationLimitException $exception) {
                $skipped[] = new SkippedInputData($input, $exception->getMessage());
            }
        }
        [$observed, $notes] = $this->observe($ended, $exploration, $declaration, $project);
        foreach ($observed as $case) {
            if ($case->expectation instanceof ReturnExpectation && $case->expectation->value === null && $case->expectation->state() === []) {
                $skipped[] = new SkippedInputData($case->input, $case->expectation->reason);
            } else {
                $cases[] = $case;
            }
        }

        $tested = array_map(static fn (TestCaseData $case): InputData => $case->input, $cases);
        $outcomes = array_map(static fn (OutcomeCoverageData $outcome): OutcomeCoverageData => $outcome->among($tested), $selection->outcomes);

        return new TestPlanData($declaration, $cases, $skipped, [...array_values($material->obstacles), ...$material->notes, ...$selection->notes, ...$notes], $material->complete && $this->solver->hasDecided(), $outcomes);
    }

    /**
     * Adds objects that show what the declaration changes: a test in which every observation stays the same would accept a call that does nothing.
     *
     * @param MaterialData $material Objects there are.
     * @param ExplorationData $exploration Explored declaration.
     * @param VerifiedDeclarationData $declaration Declaration of $project.
     * @param VerifiedProjectData $project Verified project.
     * @return MaterialData Objects for the inputs.
     */
    private function withVisibleChanges(MaterialData $material, ExplorationData $exploration, VerifiedDeclarationData $declaration, VerifiedProjectData $project): MaterialData
    {
        foreach ($exploration->constructed === null ? $this->states->changes($declaration, $project, $exploration) : [] as $change) {
            $this->solver->proceed();
            $changed = SmtBuilder::or(...array_map(static fn (ReturnPathData $path): string => SmtBuilder::and($path->point->path, $path->point->value->term), $change->exploration->returns));
            $material = $this->objects->ensure($material, $change->exploration, 'visible change of `' . (new Standard())->prettyPrintExpr($change->expression) . '`', $changed, $project, $declaration->function);
        }

        return $material;
    }

    /**
     * Adds the state after the calls, as far as it is established.
     *
     * @param list<TestCaseData> $cases Calls and how they end.
     * @param ExplorationData $exploration Explored declaration.
     * @param VerifiedDeclarationData $declaration Declaration of $project.
     * @param VerifiedProjectData $project Verified project.
     * @return array{list<TestCaseData>, list<string>} The same cases with the state, and what was left out.
     */
    private function observe(array $cases, ExplorationData $exploration, VerifiedDeclarationData $declaration, VerifiedProjectData $project): array
    {
        $this->solver->proceed($this->limits->maxObservationSolverCalls());
        $probes = $observed = $notes = [];
        foreach ($cases as $case) {
            $exception = $case->expectation instanceof ThrowExpectation ? $case->expectation->class : null;
            [$found, $limited] = $probes[$exception ?? ''] ??= $this->states->probes($declaration, $project, $exploration, $exception);
            if ($limited) {
                $notes[] = "Further state after the calls is not compared: the limit of {$this->limits->maxObservations()} observations was reached.";
            }
            $state = [];
            foreach ($found as $probe) {
                try {
                    $state[] = new ObservedValueData($probe->expression, $this->oracle->observe($probe, $case->input));
                } catch (UnestablishedException) {
                    continue;
                } catch (GenerationLimitException $exceeded) {
                    $notes[] = 'Further state after the calls is not compared. ' . $exceeded->getMessage();
                    break;
                }
            }
            $observed[] = new TestCaseData($case->input, $case->expectation->withState($state));
        }

        return [$observed, array_values(array_unique($notes))];
    }

    /**
     * Explains why a declaration cannot be called by a test at all.
     *
     * @param VerifiedDeclarationData $declaration Declaration.
     * @return string|null Reason, or null when it can.
     */
    private function obstacle(VerifiedDeclarationData $declaration): ?string
    {
        $function = $declaration->function;

        return match (true) {
            $declaration->result->status !== VerificationStatus::Verified => "Not verified ({$declaration->result->status->value}): {$declaration->result->message}",
            $declaration->nested => 'Declarations inside another function exist only once it has run.',
            $function instanceof Stmt\Function_ => null,
            $declaration->class instanceof Stmt\Trait_ => 'Methods of traits are not called directly.',
            $declaration->class?->namespacedName === null => 'Methods of anonymous classes cannot be called by name.',
            !$function->isPublic() => 'Only public methods can be called by a test.',
            default => null,
        };
    }
}
