<?php

declare(strict_types=1);

namespace PHPVerify\Generation;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\HeapData;
use PHPVerify\Analysis\Data\PropertyModelData;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\ObjectType;
use PHPVerify\Generation\Data\ConstructorData;
use PHPVerify\Generation\Data\SetupMethodData;
use PHPVerify\Generation\Exception\GenerationLimitException;
use PHPVerify\Generation\Exception\UnestablishedException;
use PHPVerify\Generation\Policy\GenerationLimitsPolicy;
use PHPVerify\Generation\Value\ObjectValue;
use PHPVerify\Project\Data\VerifiedProjectData;
use PHPVerify\Verification\Data\ExplorationData;
use PHPVerify\Verification\Data\ReturnPathData;

/**
 * Finds the constructor arguments and method calls after which an object is in a state that a function needs.
 *
 * The need is carried backwards through the methods: a state is suitable before one call if some method leaves a state
 * that is suitable then. The solver decides for each number of calls, the least first, whether a constructor can create
 * a suitable object. The calls are then chosen one by one, and the state after each is established as for any other
 * object, so what the search assumes about contracts and held objects never reaches a test unchecked.
 */
final readonly class StateSearcher
{
    /** Prefix of the constants for the properties between two calls; no generated constant uses it. */
    private const string SYMBOL = 'g!between.';

    /**
     * @param InputGenerator $inputs Selects arguments.
     * @param StateEstablisher $states Establishes the state after each call.
     * @param RepetitionGuard $repetitions Rejects calls that might run too long.
     * @param GenerationSolver $solver Decides which numbers of calls suffice.
     * @param GenerationLimitsPolicy $limits Most calls.
     */
    public function __construct(
        private InputGenerator $inputs,
        private StateEstablisher $states,
        private RepetitionGuard $repetitions,
        private GenerationSolver $solver,
        private GenerationLimitsPolicy $limits,
    ) {}

    /**
     * Finds an object with which a function has a path.
     *
     * @param ExplorationData $goal Explored function, restricted to what it is to do.
     * @param ExpressionData $parameter Its parameter for the object.
     * @param ObjectType $type Class of the object.
     * @param ConstructorData $constructor Constructor of the class.
     * @param list<SetupMethodData> $methods Methods that may change its objects.
     * @param VerifiedProjectData $project Verified project.
     * @return ObjectValue|null Object, or null when none was found within the limits.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    public function search(ExplorationData $goal, ExpressionData $parameter, ObjectType $type, ConstructorData $constructor, array $methods, VerifiedProjectData $project): ?ObjectValue
    {
        $entry = $goal->entry ?? throw new \LogicException('No heap.');
        $created = $constructor->exploration->constructed ?? throw new \LogicException('Not a constructor.');
        $suitable = [SmtBuilder::exists($goal->symbols, SmtBuilder::and(
            $goal->precondition,
            ObjectValue::isPresent($parameter),
            $this->entered($type, $entry, ObjectValue::reference($parameter), 0),
        ))];
        for ($calls = 0; $calls <= $this->limits->maxSteps(); ++$calls) {
            if ($calls > 0) {
                $suitable[] = $this->before($type, $methods, $suitable[$calls - 1], $calls);
            }
            $restricted = $this->leading($type, $constructor->exploration, $created->term, $suitable[$calls], $calls);
            if ($this->solver->isSatisfiable($restricted->symbols, $restricted->precondition)) {
                $object = $this->build($type, $constructor, $restricted, $methods, $suitable, $project);
                if ($object !== null) {
                    return $object;
                }
            }
            if ($methods === []) {
                break;
            }
        }

        return null;
    }

    /**
     * Creates an object and makes the calls that lead to a suitable state.
     *
     * @param ObjectType $type Class.
     * @param ConstructorData $constructor Constructor.
     * @param ExplorationData $restricted The constructor restricted to suitable objects.
     * @param list<SetupMethodData> $methods Methods.
     * @param non-empty-list<string> $suitable Boolean SMT condition of a state, by the number of calls still to be made.
     * @param VerifiedProjectData $project Verified project.
     * @return ObjectValue|null Object, or null when the solver or the contracts do not determine one.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    private function build(ObjectType $type, ConstructorData $constructor, ExplorationData $restricted, array $methods, array $suitable, VerifiedProjectData $project): ?ObjectValue
    {
        $input = $this->inputs->generate($restricted, $constructor->material, 1)->inputs[0] ?? null;
        try {
            $object = $input === null ? null : $this->states->construct($constructor->exploration, $input);
        } catch (UnestablishedException) {
            return null;
        }
        for ($left = count($suitable) - 1; $left > 0 && $object !== null; --$left) {
            $object = $this->after($type, $object, $methods, $suitable[$left - 1], $left - 1, $project);
        }

        return $object;
    }

    /**
     * Makes the first call that leads to a suitable state.
     *
     * @param ObjectType $type Class.
     * @param ObjectValue $object Object.
     * @param list<SetupMethodData> $methods Methods.
     * @param string $suitable Boolean SMT condition of the state after the call.
     * @param int $left Number of calls still to be made then.
     * @param VerifiedProjectData $project Verified project.
     * @return ObjectValue|null Object after the call, or null when none was found.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    private function after(ObjectType $type, ObjectValue $object, array $methods, string $suitable, int $left, VerifiedProjectData $project): ?ObjectValue
    {
        foreach ($methods as $method) {
            $restricted = $this->leading($type, $method->exploration, $method->exploration->signature->parameters['this']->term, $suitable, $left);
            $input = $this->inputs->generate($restricted, $method->material, 1, $object)->inputs[0] ?? null;
            if ($input === null) {
                continue;
            }
            try {
                $this->repetitions->admit($method->method, $input->values, $project);

                return $this->states->call($method->exploration, $method->method->name->toString(), $input);
            } catch (UnestablishedException) {
                continue;
            }
        }

        return null;
    }

    /**
     * Builds the condition of a state from which one call may lead to a suitable one.
     *
     * Every method names its constants independently, so those of each are bound, and constants of their own stand for
     * the properties between two calls.
     *
     * @param ObjectType $type Class.
     * @param list<SetupMethodData> $methods Methods.
     * @param string $suitable Boolean SMT condition of the state after the call.
     * @param int $calls Number of calls still to be made before this one.
     * @return string Boolean SMT condition.
     */
    private function before(ObjectType $type, array $methods, string $suitable, int $calls): string
    {
        $ways = array_map(function (SetupMethodData $method) use ($type, $calls): string {
            $exploration = $method->exploration;
            $object = $exploration->signature->parameters['this']->term;

            return SmtBuilder::exists($exploration->symbols, SmtBuilder::and(
                $exploration->precondition,
                $this->entered($type, $exploration->entry ?? throw new \LogicException('No heap.'), $object, $calls),
                $this->left($type, $exploration, $object, $calls - 1),
            ));
        }, $methods);

        return SmtBuilder::exists($this->symbols($type, $calls - 1), SmtBuilder::and(SmtBuilder::or(...$ways), $suitable));
    }

    /**
     * Restricts a call to those that leave the object in a suitable state.
     *
     * @param ObjectType $type Class.
     * @param ExplorationData $exploration Explored constructor or method.
     * @param string $object SMT term of the object.
     * @param string $suitable Boolean SMT condition of the state.
     * @param int $left Number of calls still to be made then.
     * @return ExplorationData Restricted paths.
     */
    private function leading(ObjectType $type, ExplorationData $exploration, string $object, string $suitable, int $left): ExplorationData
    {
        return $exploration->restricted(SmtBuilder::and($this->left($type, $exploration, $object, $left), $suitable), $this->symbols($type, $left));
    }

    /**
     * Builds the condition that a function is called with an object in the state the constants describe.
     *
     * @param ObjectType $type Class.
     * @param HeapData $heap Entry heap of the function.
     * @param string $object SMT term of the object.
     * @param int $calls Number of calls still to be made.
     * @return string Boolean SMT condition.
     */
    private function entered(ObjectType $type, HeapData $heap, string $object, int $calls): string
    {
        return SmtBuilder::and($heap->isExactly($type->model(), $object), $this->state($type, $heap, $object, $calls));
    }

    /**
     * Builds the condition that a call returns and leaves the object in the state the constants describe.
     *
     * @param ObjectType $type Class.
     * @param ExplorationData $exploration Explored constructor or method.
     * @param string $object SMT term of the object.
     * @param int $calls Number of calls still to be made.
     * @return string Boolean SMT condition.
     */
    private function left(ObjectType $type, ExplorationData $exploration, string $object, int $calls): string
    {
        return SmtBuilder::or(...array_map(
            fn (ReturnPathData $path): string => SmtBuilder::and($path->point->path, $this->state($type, $path->point->heap ?? throw new \LogicException('No heap.'), $object, $calls)),
            $exploration->returns,
        ));
    }

    /**
     * Builds the condition that the properties of an object have the values of the constants.
     *
     * @param ObjectType $type Class.
     * @param HeapData $heap Heap.
     * @param string $object SMT term of the object.
     * @param int $calls Number of calls still to be made.
     * @return string Boolean SMT condition.
     */
    private function state(ObjectType $type, HeapData $heap, string $object, int $calls): string
    {
        $properties = self::properties($type);

        return SmtBuilder::and(...array_map(
            static fn (string $name, PropertyModelData $property): string => SmtBuilder::apply('=', self::SYMBOL . "{$calls}.{$name}", $heap->read($property, $object)),
            array_keys($properties),
            $properties,
        ));
    }

    /**
     * Lists the constants for the properties of an object between two calls.
     *
     * @param ObjectType $type Class.
     * @param int $calls Number of calls still to be made.
     * @return array<string, string> SMT sort by constant.
     */
    private function symbols(ObjectType $type, int $calls): array
    {
        $symbols = [];
        foreach (self::properties($type) as $name => $property) {
            $symbols[self::SYMBOL . "{$calls}.{$name}"] = $property->type->smtSort();
        }

        return $symbols;
    }

    /**
     * Lists the properties that hold no objects, whose values mean the same in every exploration.
     *
     * @param ObjectType $type Class.
     * @return array<string, PropertyModelData> Properties by name in the state of the class.
     */
    private static function properties(ObjectType $type): array
    {
        return array_filter($type->model()->state(), static fn (PropertyModelData $property): bool => ObjectType::of($property->type) === null);
    }
}
