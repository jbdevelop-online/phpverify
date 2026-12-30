<?php

declare(strict_types=1);

namespace PHPVerify\Generation;

use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\ObjectType;
use PHPVerify\Analysis\Type\TypeInterface;
use PHPVerify\Contract\ContractReader;
use PHPVerify\Generation\Data\ConstructorData;
use PHPVerify\Generation\Data\InputData;
use PHPVerify\Generation\Data\LiteralsData;
use PHPVerify\Generation\Data\MaterialData;
use PHPVerify\Generation\Exception\GenerationLimitException;
use PHPVerify\Generation\Exception\UnestablishedException;
use PHPVerify\Generation\Policy\GenerationLimitsPolicy;
use PHPVerify\Generation\Value\ObjectValue;
use PHPVerify\Project\Data\VerifiedDeclarationData;
use PHPVerify\Project\Data\VerifiedProjectData;
use PHPVerify\Solver\SolverStatus;
use PHPVerify\SourceVerifier;
use PHPVerify\Verification\Data\ExplorationData;
use PHPVerify\VerificationStatus;

/**
 * Builds objects with their verified public constructors and brings them into further states with their verified
 * public methods. Objects are never given a state in any other way.
 */
final readonly class ObjectBuilder
{
    /** Fewest solver queries for the search of one object, however many are sought. */
    private const int LEAST_QUERIES = 60;

    /**
     * @param SourceVerifier $verifier Explores verified constructors.
     * @param LiteralReader $literals Reads the literals of constructors.
     * @param InputGenerator $inputs Selects constructor arguments.
     * @param StateEstablisher $states Establishes the state constructors leave.
     * @param SequenceExplorer $sequences Finds the states method calls reach.
     * @param SetupMethodReader $methods Lists the methods that change objects.
     * @param StateSearcher $searcher Finds the calls that lead to a state something needs.
     * @param GenerationSolver $solver Solver whose limits apply once to construction and once to the calls after it.
     * @param GenerationLimitsPolicy $limits Most objects per class and deepest nesting.
     */
    public function __construct(
        private SourceVerifier $verifier,
        private LiteralReader $literals,
        private InputGenerator $inputs,
        private StateEstablisher $states,
        private SequenceExplorer $sequences,
        private SetupMethodReader $methods,
        private StateSearcher $searcher,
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
        $states = new StateEstablisher(new ValueEstablisher(new ValueProposer($solver, $limits)));
        $methods = new SetupMethodReader($verifier, $contracts, $literals);
        $repetitions = new RepetitionGuard($limits);

        return new self(
            $verifier,
            $literals,
            $inputs,
            $states,
            new SequenceExplorer($methods, $inputs, $states, $repetitions, $limits),
            $methods,
            new StateSearcher($inputs, $states, $repetitions, $solver, $limits),
            $solver,
            $limits,
        );
    }

    /**
     * Builds objects of all classes among types: first as constructed, then in the states method calls reach.
     *
     * The arguments of constructors and of these calls are objects as constructed.
     *
     * @param list<TypeInterface> $types Parameter types.
     * @param LiteralsData $literals Literals of the function the objects are for, which arguments are taken from too.
     * @param VerifiedProjectData $project Verified project.
     * @param Stmt\Function_|Stmt\ClassMethod $function Function the objects are for.
     * @param VerifiedDeclarationData|null $exact Method that is not verified but may bring objects into states too, since its paths are exact; null for none.
     * @return MaterialData Literals with the objects, and the reasons where there are none or states may be missing.
     */
    public function build(array $types, LiteralsData $literals, VerifiedProjectData $project, Stmt\Function_|Stmt\ClassMethod $function, ?VerifiedDeclarationData $exact = null): MaterialData
    {
        $material = $this->construct($types, $literals, $project, 0, $function);
        $sources = array_map(self::byClass(...), $material->objects);
        $objects = $notes = [];
        $complete = $material->complete;
        foreach ($this->limits->maxCalls() > 0 ? $sources : [] as $key => $classes) {
            $objects[$key] = $material->objects[$key];
            foreach ($classes as $constructed) {
                $this->solver->proceed(intdiv($this->limits->maxSetupSolverCalls(), array_sum(array_map(count(...), $sources))));
                $selection = $this->sequences->explore(
                    $constructed[0]->type,
                    $constructed,
                    $literals,
                    $project,
                    $this->arguments($project),
                    $exact,
                );
                $objects[$key] = [...$objects[$key], ...$selection->objects];
                $notes = [...$notes, ...$selection->notes];
                $complete = $complete && $selection->complete;
            }
        }

        return new MaterialData($literals, [...$material->objects, ...$objects], $material->obstacles, $notes, $complete);
    }

    /**
     * Provides the objects that methods called to build others are given, which are as constructed.
     *
     * @param VerifiedProjectData $project Verified project.
     * @return \Closure(list<TypeInterface>, LiteralsData): MaterialData Objects of the classes among types.
     */
    private function arguments(VerifiedProjectData $project): \Closure
    {
        return fn (array $types, LiteralsData $literals): MaterialData => $this->construct($types, $literals, $project, 1);
    }

    /**
     * Groups objects by class.
     *
     * @param non-empty-list<ObjectValue> $objects Objects.
     * @return non-empty-array<string, non-empty-list<ObjectValue>> Objects by class.
     */
    private static function byClass(array $objects): array
    {
        $classes = [];
        foreach ($objects as $object) {
            $classes[$object->type->key][] = $object;
        }

        return $classes;
    }

    /**
     * Lists the classes whose objects stand for a type: the class itself, or for an abstract one its concrete subclasses.
     *
     * @param ObjectType $type Class.
     * @param Stmt\Function_|Stmt\ClassMethod|null $function Function the objects are for; a method is not called on an object of a subclass that overrides it.
     * @return non-empty-list<ObjectType> Classes.
     * @throws UnsupportedException When there are none.
     */
    private static function concrete(ObjectType $type, Stmt\Function_|Stmt\ClassMethod|null $function): array
    {
        if (!$type->model()->declaration->isAbstract()) {
            return [$type];
        }
        $own = $function instanceof Stmt\ClassMethod && !$function->isStatic() && in_array($function, $type->model()->methods, true) ? $function : null;
        $classes = array_filter($type->subtypes(), static fn (ObjectType $class): bool => !$class->model()->declaration->isAbstract() && ($own === null || $class->model()->method($own->name->toString()) === $own));

        return $classes === [] ? throw new UnsupportedException('the class is abstract, and no known subclass can be used.') : array_values($classes);
    }

    /**
     * Adds objects in states that allow a function what the objects there are do not.
     *
     * The constructor arguments and method calls that lead there are searched. Whether a function really does it for
     * an object remains to be established.
     *
     * @param MaterialData $material Objects there are.
     * @param ExplorationData $exploration Explored function.
     * @param array<string, string> $conditions Boolean SMT condition of what it is to do, by description.
     * @param VerifiedProjectData $project Verified project.
     * @param Stmt\Function_|Stmt\ClassMethod $function The function.
     * @param array<string, string> $further Conditions to search for with the queries that the others leave.
     * @return MaterialData The same material if no object was found.
     */
    public function extend(MaterialData $material, ExplorationData $exploration, array $conditions, VerifiedProjectData $project, Stmt\Function_|Stmt\ClassMethod $function, array $further = []): MaterialData
    {
        $parameters = array_filter($exploration->signature->parameters, static fn (ExpressionData $parameter): bool => isset($material->objects[ObjectType::of($parameter->sort)->key ?? '']));
        $objects = $material->objects;
        $added = $notes = [];
        $left = $this->limits->maxSetupSolverCalls();
        $waiting = count($further);
        foreach ($parameters === [] ? [] : [...$conditions, ...$further] as $purpose => $condition) {
            $share = isset($conditions[$purpose]) ? max(self::LEAST_QUERIES, intdiv($this->limits->maxSetupSolverCalls(), count($conditions))) : intdiv(max(0, $left), $waiting--);
            $this->solver->proceed($share);
            try {
                foreach ($parameters as $name => $parameter) {
                    $key = ObjectType::of($parameter->sort)->key ?? '';
                    if ($this->isAllowed($exploration, $condition, $name, $added[$key] ?? [])) {
                        continue 2;
                    }
                    $object = $this->firstAllowing($exploration, $condition, $parameter, $material->literals, $project, $function);
                    if ($object !== null && !in_array($object->state(), array_map(static fn (ObjectValue $known): string => $known->state(), $objects[$key]), true)) {
                        $objects[$key][] = $added[$key][] = $object;
                        continue 2;
                    }
                }
                $notes[] = "No object allowing the {$purpose} was found with up to {$this->limits->maxSteps()} method calls.";
            } catch (GenerationLimitException $exception) {
                $notes[] = "The search for an object allowing the {$purpose} was stopped. {$exception->getMessage()}";
            } finally {
                $left -= $share - $this->solver->remaining();
            }
        }

        return new MaterialData($material->literals, $objects, $material->obstacles, [...$material->notes, ...$notes], $material->complete);
    }

    /**
     * Adds objects for which a function may do something, unless there is one among those there are.
     *
     * @param MaterialData $material Objects there are.
     * @param ExplorationData $exploration Explored code that calls the function with its parameters.
     * @param string $purpose Description of what it is to do.
     * @param string $condition Boolean SMT condition of it.
     * @param VerifiedProjectData $project Verified project.
     * @param Stmt\Function_|Stmt\ClassMethod $function The function.
     * @return MaterialData The same material if there is such an object, or none is possible.
     */
    public function ensure(MaterialData $material, ExplorationData $exploration, string $purpose, string $condition, VerifiedProjectData $project, Stmt\Function_|Stmt\ClassMethod $function): MaterialData
    {
        try {
            foreach ($exploration->signature->parameters as $name => $parameter) {
                if ($this->isAllowed($exploration, $condition, $name, $material->objects[ObjectType::of($parameter->sort)->key ?? ''] ?? [])) {
                    return $material;
                }
            }
            if ($this->solver->check($exploration->symbols, SmtBuilder::and($exploration->precondition, $condition))->status === SolverStatus::Unsatisfiable) {
                return $material;
            }
        } catch (GenerationLimitException) {
            return $material;
        }

        return $this->extend($material, $exploration, [$purpose => $condition], $project, $function);
    }

    /**
     * Tells whether one of some objects allows a function something.
     *
     * @param ExplorationData $exploration Explored function.
     * @param string $condition Boolean SMT condition of what it is to do.
     * @param string $name Its parameter for the object.
     * @param list<ObjectValue> $objects Objects.
     * @return bool True when one certainly may.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    private function isAllowed(ExplorationData $exploration, string $condition, string $name, array $objects): bool
    {
        $any = SmtBuilder::or(...array_map(static fn (ObjectValue $object): string => (new InputData([$name => $object], ''))->matches($exploration), $objects));

        return $objects !== [] && $this->solver->isSatisfiable($exploration->symbols, SmtBuilder::and($exploration->precondition, $condition, $any));
    }

    /**
     * Constructs an object of the first possible class whose state allows a function something.
     *
     * @param ExplorationData $exploration Explored function.
     * @param string $condition Boolean SMT condition of what it is to do.
     * @param ExpressionData $parameter Its parameter for the object.
     * @param LiteralsData $literals Literals of the function the objects are for.
     * @param VerifiedProjectData $project Verified project.
     * @param Stmt\Function_|Stmt\ClassMethod $function The function.
     * @return ObjectValue|null Object, or null when none was found.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    private function firstAllowing(ExplorationData $exploration, string $condition, ExpressionData $parameter, LiteralsData $literals, VerifiedProjectData $project, Stmt\Function_|Stmt\ClassMethod $function): ?ObjectValue
    {
        foreach (self::concrete(ObjectType::of($parameter->sort) ?? throw new \LogicException('Not an object.'), $function) as $type) {
            try {
                $object = $this->searcher->search(
                    $exploration->restricted($condition),
                    $parameter,
                    $type,
                    new ConstructorData(...$this->constructor($type, $literals, $project, 0)),
                    $this->methods->methods($type, $literals, $project, $this->arguments($project), null)[0],
                    $project,
                );
            } catch (UnsupportedException|UnestablishedException) {
                continue;
            }
            if ($object !== null) {
                return $object;
            }
        }

        return null;
    }

    /**
     * Constructs objects of all classes among types.
     *
     * @param list<TypeInterface> $types Parameter types.
     * @param LiteralsData $literals Literals of the function the objects are for.
     * @param VerifiedProjectData $project Verified project.
     * @param int $depth Number of objects these are nested in.
     * @param Stmt\Function_|Stmt\ClassMethod|null $function Function the objects are for, if they are its arguments.
     * @return MaterialData Literals with the constructed objects, and the reasons where there are none.
     */
    private function construct(array $types, LiteralsData $literals, VerifiedProjectData $project, int $depth, Stmt\Function_|Stmt\ClassMethod|null $function = null): MaterialData
    {
        $objects = $obstacles = [];
        foreach (array_filter(array_map(ObjectType::of(...), $types)) as $type) {
            if (isset($objects[$type->key]) || isset($obstacles[$type->key])) {
                continue;
            }
            try {
                $objects[$type->key] = $this->instances(self::concrete($type, $function), $literals, $project, $depth);
            } catch (UnsupportedException|UnestablishedException|GenerationLimitException $exception) {
                $obstacles[$type->key] = "No {$type->name()} object can be constructed: {$exception->getMessage()}";
            }
        }

        return new MaterialData($literals, $objects, $obstacles, complete: $obstacles === []);
    }

    /**
     * Constructs objects of several classes.
     *
     * @param non-empty-list<ObjectType> $classes Classes.
     * @param LiteralsData $literals Literals of the function the objects are for.
     * @param VerifiedProjectData $project Verified project.
     * @param int $depth Number of objects these are nested in.
     * @return non-empty-list<ObjectValue> Objects in distinct states.
     * @throws UnsupportedException When no constructor can be used.
     * @throws UnestablishedException When no arguments establish a complete state.
     * @throws GenerationLimitException When a limit is exceeded before an object was constructed.
     */
    private function instances(array $classes, LiteralsData $literals, VerifiedProjectData $project, int $depth): array
    {
        $objects = [];
        foreach ($classes as $class) {
            try {
                array_push($objects, ...$this->objects($class, $literals, $project, $depth));
            } catch (UnsupportedException|UnestablishedException|GenerationLimitException $exception) {
                $failure ??= $exception;
            }
        }

        return $objects === [] ? throw $failure ?? new \LogicException('No classes.') : $objects;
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
        $declaration = $project->constructor($type->model());
        if ($declaration?->result->status !== VerificationStatus::Verified || !$declaration->function->isPublic()) {
            throw new UnsupportedException('the class has no verified public constructor.');
        }
        $exploration = $this->verifier->explore($declaration, $project);
        $merged = $literals->with($this->literals->read($declaration->function, $project->scope->classes()));

        return [$exploration, $this->construct(array_values(array_map(static fn (ExpressionData $parameter): TypeInterface => $parameter->sort, $exploration->signature->parameters)), $merged, $project, $depth + 1)];
    }
}
