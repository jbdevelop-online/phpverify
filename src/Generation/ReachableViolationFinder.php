<?php

declare(strict_types=1);

namespace PHPVerify\Generation;

use PhpParser\Node\Stmt;
use PhpParser\ParserFactory;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\ObligationEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\ObjectType;
use PHPVerify\Analysis\Type\TypeInterface;
use PHPVerify\Analysis\Value\ValueInterface;
use PHPVerify\Contract\ContractReader;
use PHPVerify\Contract\FunctionNameResolver;
use PHPVerify\CounterexampleKind;
use PHPVerify\Generation\Data\InputData;
use PHPVerify\Generation\Data\MaterialData;
use PHPVerify\Generation\Exception\GenerationLimitException;
use PHPVerify\Generation\Exception\UnestablishedException;
use PHPVerify\Generation\Policy\CandidateValuePolicy;
use PHPVerify\Generation\Policy\GenerationLimitsPolicy;
use PHPVerify\Generation\Value\ArrayValue;
use PHPVerify\Generation\Value\ObjectValue;
use PHPVerify\Project\Data\VerifiedDeclarationData;
use PHPVerify\Project\Data\VerifiedFileData;
use PHPVerify\Project\Data\VerifiedProjectData;
use PHPVerify\Solver\Solver;
use PHPVerify\Solver\SolverStatus;
use PHPVerify\SourceVerifier;
use PHPVerify\Verification\AbstractionEnum;
use PHPVerify\Verification\Data\ExplorationData;
use PHPVerify\Verification\ResultWriter;
use PHPVerify\Verification\VerificationScope;
use PHPVerify\VerificationResult;
use PHPVerify\VerificationStatus;

/**
 * Searches the states objects certainly reach for one in which a declaration violates its contract.
 *
 * The verifier reports a violation that depends on a supplied object as unknown, since no execution need bring an
 * object into the state its counterexample shows. An object built by verified constructors and methods, or by
 * the declaration itself where its paths are exact, does exist, so a violation starting from it is a fact. Finding none says nothing.
 */
final readonly class ReachableViolationFinder
{
    /**
     * @param SourceVerifier $verifier Explores the declarations.
     * @param GenerationSolver $solver Solver whose limits apply once to the objects and once to the violations of each declaration.
     * @param LiteralReader $literals Reads the literals of declarations.
     * @param ObjectBuilder $objects Builds the objects.
     * @param WitnessFinder $witnesses Finds arguments leading to a violation.
     */
    public function __construct(
        private SourceVerifier $verifier,
        private GenerationSolver $solver,
        private LiteralReader $literals,
        private ObjectBuilder $objects,
        private WitnessFinder $witnesses,
    ) {}

    /**
     * Creates a finder of the default services.
     *
     * @param SourceVerifier $verifier Explores the declarations.
     * @param Solver $solver Decides the queries of the search.
     * @param GenerationLimitsPolicy $limits Limits per declaration.
     * @return self Finder.
     */
    public static function create(
        SourceVerifier $verifier,
        Solver $solver,
        GenerationLimitsPolicy $limits = new GenerationLimitsPolicy(solverCalls: 150, calls: 2, states: 8, setups: 2, setupSolverCalls: 200, seconds: 10, steps: 4),
    ): self {
        $bounded = new GenerationSolver($solver, $limits);
        $candidates = new CandidateValuePolicy();
        $contracts = new ContractReader((new ParserFactory())->createForHostVersion());
        $literals = new LiteralReader($contracts, $limits);
        $witnesses = new WitnessFinder($bounded, $candidates, new SmallestValueProposer($bounded, $limits));
        $inputs = new InputGenerator($bounded, $limits, $candidates, $witnesses);

        return new self($verifier, $bounded, $literals, ObjectBuilder::create($verifier, $bounded, $limits, $contracts, $literals, $inputs), $witnesses);
    }

    /**
     * Replaces the results of the declarations that certainly fail.
     *
     * @param VerifiedProjectData $project Verified project.
     * @return VerifiedProjectData Same project, in which these are disproved, or unknown with inputs reaching the failure where only PHP's behaviour there is not modelled.
     */
    public function refine(VerifiedProjectData $project): VerifiedProjectData
    {
        return new VerifiedProjectData(array_map(fn (VerifiedFileData $file): VerifiedFileData => new VerifiedFileData(
            $file->path,
            array_map(fn (VerifiedDeclarationData $declaration): VerifiedDeclarationData => new VerifiedDeclarationData(
                $declaration->function,
                $declaration->class,
                $declaration->result->status === VerificationStatus::Unknown && $declaration->result->kind === CounterexampleKind::Symbolic ? $this->result($declaration, $project) : $declaration->result,
                $declaration->nested,
            ), $file->declarations),
            $file->error,
        ), $project->files), $project->scope);
    }

    /**
     * Searches a violation of one declaration.
     *
     * @param VerifiedDeclarationData $declaration Declaration of $project whose counterexample is symbolic.
     * @param VerifiedProjectData $project Verified project.
     * @return VerificationResult New result, or the present one when nothing was found.
     */
    private function result(VerifiedDeclarationData $declaration, VerifiedProjectData $project): VerificationResult
    {
        $result = $declaration->result;
        $this->solver->begin();
        try {
            $exploration = $this->verifier->exploreUnverified($declaration, $project);
            if ($exploration->abstractions !== [AbstractionEnum::SuppliedObjects]) {
                return $result;
            }
            $undefined = $exploration->undefinedContract();
            $violations = $undefined === SmtBuilder::false() || $this->solver->check($exploration->symbols, $undefined)->status === SolverStatus::Unsatisfiable
                ? $exploration->contractViolations()
                : [];
            if (!$this->isPossible($exploration, $violations)) {
                return $result;
            }
            $material = $this->objects->build(
                array_values(array_map(static fn (ExpressionData $parameter): TypeInterface => $parameter->sort, $exploration->signature->parameters)),
                $this->literals->read($declaration->function, $project->scope->classes()),
                $project,
                $declaration->function,
                $declaration,
            );
            $this->solver->proceed();
            $found = $this->reachable($result, $exploration, $violations, $material, $project->scope);
            if ($found?->status === VerificationStatus::Disproved) {
                return $found;
            }
            $result = $found ?? $result;
            $extended = $this->objects->extend($material, $exploration->modelled(), $violations, $project, $declaration->function);
            if ($extended !== $material) {
                $this->solver->proceed();
                $found = $this->reachable($result, $exploration, $violations, $extended, $project->scope);
            }
        } catch (UnsupportedException|UnestablishedException|GenerationLimitException) {
            return $result;
        }

        return $found ?? $result;
    }

    /**
     * Tells whether a violation is possible for well-formed objects, without which building objects is in vain.
     *
     * The verifier may have reported one that only an object it does not assume well-formed can lead to.
     *
     * @param ExplorationData $exploration Explored declaration, whose supplied objects are well-formed.
     * @param array<string, string> $violations Boolean SMT condition of each violation to search.
     * @return bool False when no such object leads to one.
     */
    private function isPossible(ExplorationData $exploration, array $violations): bool
    {
        $condition = SmtBuilder::or(...array_values($violations), ...$exploration->obligations->conditions(ObligationEnum::IntegerSafety));

        return $condition !== SmtBuilder::false()
            && $this->solver->check($exploration->symbols, SmtBuilder::and($exploration->precondition, $condition))->status !== SolverStatus::Unsatisfiable;
    }

    /**
     * Searches given objects for one with which the declaration fails.
     *
     * @param VerificationResult $result Present result.
     * @param ExplorationData $exploration Explored declaration whose paths are exact for given objects.
     * @param array<string, string> $violations Boolean SMT condition of each violation to search, by description.
     * @param MaterialData $material Literals and objects to use.
     * @param VerificationScope $scope Scope holding the results of the constructors and methods that build the objects.
     * @return VerificationResult|null Disproved result, or unknown one naming an operation that fails; null when no object was found.
     * @throws UnsupportedException When a parameter's type has no candidates.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    private function reachable(VerificationResult $result, ExplorationData $exploration, array $violations, MaterialData $material, VerificationScope $scope): ?VerificationResult
    {
        $modelled = $exploration->modelled();
        foreach ($violations as $violated => $condition) {
            $inputs = $this->inputs($modelled, $condition, $material);
            if ($inputs !== null) {
                return self::reached($result, VerificationStatus::Disproved, ucfirst($violated) . ' violated for an object that its constructor and methods build.', null, $inputs, $scope);
            }
        }
        $unsafe = SmtBuilder::or(...$exploration->obligations->conditions(ObligationEnum::IntegerSafety));
        $inputs = $this->inputs($exploration, $unsafe, $material);

        return $inputs === null ? null : $this->unsafe($result, $exploration, new InputData($inputs, ObligationEnum::IntegerSafety->description()), $scope);
    }

    /**
     * Finds arguments leading to a violation, trying each object to call a method on, since the other arguments depend on its state.
     *
     * @param ExplorationData $exploration Explored declaration.
     * @param string $violation Boolean SMT condition of the violation.
     * @param MaterialData $material Literals and objects to use.
     * @return array<string, ValueInterface>|null Value of every parameter, or null when none was found.
     * @throws UnsupportedException When a parameter's type has no candidates.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    private function inputs(ExplorationData $exploration, string $violation, MaterialData $material): ?array
    {
        if ($violation === SmtBuilder::false()) {
            return null;
        }
        $receiver = $exploration->signature->parameters['this'] ?? null;
        if ($receiver === null) {
            return $this->witnesses->find($exploration, $violation, $material);
        }
        foreach ($material->objects[ObjectType::of($receiver->sort)->key ?? ''] ?? [] as $object) {
            $inputs = $this->witnesses->find($exploration, $violation, $material, ['this' => $object]);
            if ($inputs !== null) {
                return $inputs;
            }
        }

        return null;
    }

    /**
     * Names the operation whose outcome is not modelled for given arguments.
     *
     * @param VerificationResult $result Present result.
     * @param ExplorationData $exploration Explored declaration.
     * @param InputData $input Arguments leading to the operation.
     * @param VerificationScope $scope Scope holding the results of the constructors and methods that build the objects.
     * @return VerificationResult Unknown result with these arguments.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    private function unsafe(VerificationResult $result, ExplorationData $exploration, InputData $input, VerificationScope $scope): VerificationResult
    {
        foreach ($exploration->operations as $operation) {
            if ($this->solver->isSatisfiable($exploration->symbols, SmtBuilder::and($exploration->precondition, $input->matches($exploration), $operation->violation()))) {
                return self::reached($result, $result->status, ResultWriter::unestablished(ObligationEnum::IntegerSafety, operation: $operation), $operation->line(), $input->values, $scope);
            }
        }

        return $result;
    }

    /**
     * Describes a failure that certainly happens, if what the result and the ways to build the objects assume is true.
     *
     * @param VerificationResult $result Present result.
     * @param VerificationStatus $status New status.
     * @param string $message New explanation.
     * @param int|null $line Line it is about, when one is known.
     * @param array<string, ValueInterface> $inputs Arguments leading to it.
     * @param VerificationScope $scope Scope holding the results of the constructors and methods that build the objects.
     * @return VerificationResult Result with these arguments.
     */
    private static function reached(VerificationResult $result, VerificationStatus $status, string $message, ?int $line, array $inputs, VerificationScope $scope): VerificationResult
    {
        $input = new InputData($inputs, $message);
        $assumed = array_map(static fn (Stmt\ClassMethod $method): array => $scope->result($method)->assumedUndeclared ?? [], self::building(array_values($inputs), $scope));

        return (new VerificationResult($result->name, $result->line, $status, $message, class: $result->class, causeLine: $line, assumedUndeclared: FunctionNameResolver::distinct(array_merge($result->assumedUndeclared, ...$assumed))))
            ->withCounterexample($input->describe(), $input->expressions(), CounterexampleKind::Reachable);
    }

    /**
     * Lists the constructors and methods called to build values.
     *
     * @param list<ValueInterface> $values Values.
     * @param VerificationScope $scope Scope resolving constructors.
     * @return list<Stmt\ClassMethod> Constructors, declared or implicit, and methods, those that build arguments included.
     */
    private static function building(array $values, VerificationScope $scope): array
    {
        $methods = [];
        foreach ($values as $value) {
            $parts = $value instanceof ArrayValue ? array_values($value->elements) : [];
            if ($value instanceof ObjectValue) {
                $class = $value->type->model();
                $methods[] = [$scope->constructor($class)];
                $parts = array_values($value->arguments);
                foreach ($value->calls as $call) {
                    $methods[] = [$class->method($call->method)];
                    $parts = [...$parts, ...array_values($call->arguments)];
                }
            }
            $methods[] = self::building($parts, $scope);
        }

        return array_values(array_filter(array_merge(...$methods)));
    }
}
