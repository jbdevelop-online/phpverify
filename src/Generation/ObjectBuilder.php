<?php

declare(strict_types=1);

namespace PHPVerify\Generation;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\HeapData;
use PHPVerify\Analysis\Data\PropertyModelData;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\ObjectType;
use PHPVerify\Analysis\Type\TypeInterface;
use PHPVerify\Contract\ContractReader;
use PHPVerify\Generation\Data\LiteralsData;
use PHPVerify\Generation\Data\MaterialData;
use PHPVerify\Generation\Exception\GenerationLimitException;
use PHPVerify\Generation\Exception\UnestablishedException;
use PHPVerify\Generation\Policy\GenerationLimitsPolicy;
use PHPVerify\Generation\Value\ObjectValue;
use PHPVerify\Project\Data\VerifiedDeclarationData;
use PHPVerify\Project\Data\VerifiedProjectData;
use PHPVerify\SourceVerifier;
use PHPVerify\Verification\Data\ExplorationData;
use PHPVerify\Verification\Data\ReturnPathData;
use PHPVerify\VerificationStatus;

/**
 * Builds objects with their verified public constructors and brings them into further states with their verified
 * public methods. Objects are never given a state in any other way.
 */
final readonly class ObjectBuilder
{
    /** Prefix of the constants for shared property values; no generated constant uses it. */
    private const string SYMBOL = 'g!shared.';

    /**
     * @param SourceVerifier $verifier Explores verified constructors.
     * @param LiteralReader $literals Reads the literals of constructors.
     * @param InputGenerator $inputs Selects constructor arguments.
     * @param StateEstablisher $states Establishes the state constructors leave.
     * @param SequenceExplorer $sequences Finds the states method calls reach.
     * @param GenerationSolver $solver Solver whose limits apply once to construction and once to the calls after it.
     * @param GenerationLimitsPolicy $limits Most objects per class and deepest nesting.
     */
    public function __construct(
        private SourceVerifier $verifier,
        private LiteralReader $literals,
        private InputGenerator $inputs,
        private StateEstablisher $states,
        private SequenceExplorer $sequences,
        private GenerationSolver $solver,
        private GenerationLimitsPolicy $limits,
    ) {}

    /**
     * Creates a builder of the default services.
     *
     * @param SourceVerifier $verifier Explores verified constructors and methods.
     * @param GenerationSolver $solver Solver of the generation the objects are for.
     * @param GenerationLimitsPolicy $limits Limits of that generation.
     * @param ContractReader $contracts Reads contracts.
     * @param LiteralReader $literals Reads literals.
     * @param InputGenerator $inputs Selects arguments.
     * @return self Builder.
     */
    public static function create(SourceVerifier $verifier, GenerationSolver $solver, GenerationLimitsPolicy $limits, ContractReader $contracts, LiteralReader $literals, InputGenerator $inputs): self
    {
        $states = new StateEstablisher(new ValueEstablisher($solver, $limits));

        return new self($verifier, $literals, $inputs, $states, new SequenceExplorer($verifier, $contracts, $literals, $inputs, $states, new RepetitionGuard($limits), $limits), $solver, $limits);
    }

    /**
     * Builds objects of all classes among types: first as constructed, then in the states method calls reach.
     *
     * The arguments of constructors and of these calls are objects as constructed.
     *
     * @param list<TypeInterface> $types Parameter types.
     * @param LiteralsData $literals Literals of the function the objects are for, which arguments are taken from too.
     * @param VerifiedProjectData $project Verified project.
     * @param VerifiedDeclarationData|null $exact Method that is not verified but may bring objects into states too, since its paths are exact; null for none.
     * @return MaterialData Literals with the objects, and the reasons where there are none or states may be missing.
     */
    public function build(array $types, LiteralsData $literals, VerifiedProjectData $project, ?VerifiedDeclarationData $exact = null): MaterialData
    {
        $material = $this->construct($types, $literals, $project, 0);
        $objects = $notes = [];
        $complete = $material->complete;
        foreach ($this->limits->maxCalls() > 0 ? $material->objects : [] as $key => $constructed) {
            $this->solver->proceed(intdiv($this->limits->maxSetupSolverCalls(), count($material->objects)));
            $selection = $this->sequences->explore(
                $constructed[0]->type,
                $constructed,
                $literals,
                $project,
                fn (array $types, LiteralsData $literals): MaterialData => $this->construct($types, $literals, $project, 1),
                $exact,
            );
            $objects[$key] = [...$constructed, ...$selection->objects];
            $notes = [...$notes, ...$selection->notes];
            $complete = $complete && $selection->complete;
        }

        return new MaterialData($literals, [...$material->objects, ...$objects], $material->obstacles, $notes, $complete);
    }

    /**
     * Adds objects in states that allow a function what the objects there are do not.
     *
     * Only the states constructors create are searched. Whether a function really does it for an object remains to be established.
     *
     * @param MaterialData $material Objects there are.
     * @param ExplorationData $exploration Explored function.
     * @param list<string> $conditions Boolean SMT conditions of what no input was found for.
     * @param VerifiedProjectData $project Verified project.
     * @return MaterialData The same material when no object was found.
     */
    public function extend(MaterialData $material, ExplorationData $exploration, array $conditions, VerifiedProjectData $project): MaterialData
    {
        $objects = $material->objects;
        $this->solver->proceed($this->limits->maxSetupSolverCalls());
        foreach ($conditions as $condition) {
            foreach ($exploration->signature->parameters as $parameter) {
                $key = ObjectType::of($parameter->sort)?->key;
                if (!isset($objects[$key ?? ''])) {
                    continue;
                }
                try {
                    $object = $this->allowing($exploration, $condition, $parameter, $material->literals, $project);
                } catch (UnsupportedException|UnestablishedException) {
                    continue;
                } catch (GenerationLimitException) {
                    break 2;
                }
                if ($object !== null && !in_array($object->state(), array_map(static fn (ObjectValue $known): string => $known->state(), $objects[$key]), true)) {
                    $objects[$key][] = $object;
                }
            }
        }

        return $objects === $material->objects ? $material : new MaterialData($material->literals, $objects, $material->obstacles, $material->notes, $material->complete);
    }

    /**
     * Constructs an object whose state allows a function something.
     *
     * The function and the constructor are explored separately and may name their constants alike, so those of the
     * function are bound, and constants of their own stand for the properties, which both share.
     *
     * @param ExplorationData $exploration Explored function.
     * @param string $condition Boolean SMT condition of what it is to do.
     * @param ExpressionData $parameter Its parameter for the object.
     * @param LiteralsData $literals Literals of the function the objects are for.
     * @param VerifiedProjectData $project Verified project.
     * @return ObjectValue|null Object, or null when no constructor arguments were found.
     * @throws UnsupportedException When the constructor cannot be used.
     * @throws UnestablishedException When the arguments do not establish a complete state.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    private function allowing(ExplorationData $exploration, string $condition, ExpressionData $parameter, LiteralsData $literals, VerifiedProjectData $project): ?ObjectValue
    {
        $type = ObjectType::of($parameter->sort) ?? throw new \LogicException('Not an object.');
        [$constructor, $material] = $this->constructor($type, $literals, $project, 0);
        $object = $constructor->constructed ?? throw new \LogicException('Not a constructor.');
        $entry = $exploration->entry ?? throw new \LogicException('No heap.');
        $properties = array_filter($type->model()->properties, static fn (PropertyModelData $property): bool => ObjectType::of($property->type) === null);
        $shared = [];
        foreach ($properties as $name => $property) {
            $shared[self::SYMBOL . $name] = $property->type->smtSort();
        }
        $state = static fn (HeapData $heap, string $reference): string => SmtBuilder::and(...array_map(
            static fn (string $name): string => SmtBuilder::apply('=', self::SYMBOL . $name, $heap->read($properties[$name], $reference)),
            array_keys($properties),
        ));
        $allowed = SmtBuilder::exists($exploration->symbols, SmtBuilder::and($exploration->precondition, $condition, ObjectValue::isPresent($parameter), $state($entry, ObjectValue::reference($parameter))));
        $created = SmtBuilder::or(...array_map(
            static fn (ReturnPathData $path): string => SmtBuilder::and($path->point->path, $state($path->point->heap ?? throw new \LogicException('No heap.'), $object->term)),
            $constructor->returns,
        ));
        $input = $this->inputs->generate($constructor->restricted(SmtBuilder::and($created, $allowed), $shared), $material, 1)->inputs[0] ?? null;

        return $input === null ? null : $this->states->construct($constructor, $input);
    }

    /**
     * Constructs objects of all classes among types.
     *
     * @param list<TypeInterface> $types Parameter types.
     * @param LiteralsData $literals Literals of the function the objects are for.
     * @param VerifiedProjectData $project Verified project.
     * @param int $depth Number of objects these are nested in.
     * @return MaterialData Literals with the constructed objects, and the reasons where there are none.
     */
    private function construct(array $types, LiteralsData $literals, VerifiedProjectData $project, int $depth): MaterialData
    {
        $objects = $obstacles = [];
        foreach (array_filter(array_map(ObjectType::of(...), $types)) as $type) {
            if (isset($objects[$type->key]) || isset($obstacles[$type->key])) {
                continue;
            }
            try {
                $objects[$type->key] = $this->objects($type, $literals, $project, $depth);
            } catch (UnsupportedException|UnestablishedException|GenerationLimitException $exception) {
                $obstacles[$type->key] = "No {$type->name()} object can be constructed: {$exception->getMessage()}";
            }
        }

        return new MaterialData($literals, $objects, $obstacles, complete: $obstacles === []);
    }

    /**
     * Constructs objects of one class.
     *
     * @param ObjectType $type Class.
     * @param LiteralsData $literals Literals of the function the objects are for.
     * @param VerifiedProjectData $project Verified project.
     * @param int $depth Number of objects these are nested in.
     * @return non-empty-list<ObjectValue> Objects in distinct states.
     * @throws UnsupportedException When the constructor cannot be used.
     * @throws UnestablishedException When no arguments establish a complete state.
     * @throws GenerationLimitException When a limit is exceeded before an object was constructed.
     */
    private function objects(ObjectType $type, LiteralsData $literals, VerifiedProjectData $project, int $depth): array
    {
        [$exploration, $material] = $this->constructor($type, $literals, $project, $depth);
        $objects = [];
        $failure = null;
        foreach ($this->inputs->generate($exploration, $material, $this->limits->maxObjects())->inputs as $input) {
            try {
                $object = $this->states->construct($exploration, $input);
                $objects[$object->state()] ??= $object;
            } catch (UnestablishedException|GenerationLimitException $exception) {
                $failure ??= $exception;
                if ($exception instanceof GenerationLimitException) {
                    break;
                }
            }
        }

        return $objects === [] ? throw $failure ?? new UnestablishedException('no constructor arguments were found.') : array_values($objects);
    }

    /**
     * Explores the constructor of a class and constructs the objects its arguments may be.
     *
     * @param ObjectType $type Class.
     * @param LiteralsData $literals Literals of the function the objects are for.
     * @param VerifiedProjectData $project Verified project.
     * @param int $depth Number of objects these are nested in.
     * @return array{ExplorationData, MaterialData} Explored constructor and what its arguments are made of.
     * @throws UnsupportedException When the constructor cannot be used.
     */
    private function constructor(ObjectType $type, LiteralsData $literals, VerifiedProjectData $project, int $depth): array
    {
        if ($depth >= $this->limits->maxDepth()) {
            throw new UnsupportedException("objects are nested more than {$this->limits->maxDepth()} deep.");
        }
        $constructor = $type->model()->method('__construct');
        $declaration = $constructor === null ? null : $project->declaration($constructor);
        if ($declaration?->result->status !== VerificationStatus::Verified || !$declaration->function->isPublic()) {
            throw new UnsupportedException('the class has no verified public constructor.');
        }
        $exploration = $this->verifier->explore($declaration, $project);
        $merged = $literals->with($this->literals->read($declaration->function, $project->scope->classes()));

        return [$exploration, $this->construct(array_values(array_map(static fn (ExpressionData $parameter): TypeInterface => $parameter->sort, $exploration->signature->parameters)), $merged, $project, $depth + 1)];
    }
}
