<?php

declare(strict_types=1);

namespace PHPVerify\Generation;

use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Type\ObjectType;
use PHPVerify\Analysis\Type\TypeInterface;
use PHPVerify\Generation\Data\InputData;
use PHPVerify\Generation\Data\LiteralsData;
use PHPVerify\Generation\Data\MaterialData;
use PHPVerify\Generation\Data\SetupMethodData;
use PHPVerify\Generation\Data\StateSelectionData;
use PHPVerify\Generation\Exception\GenerationLimitException;
use PHPVerify\Generation\Exception\UnestablishedException;
use PHPVerify\Generation\Policy\GenerationLimitsPolicy;
use PHPVerify\Generation\Value\ObjectValue;
use PHPVerify\Project\Data\VerifiedDeclarationData;
use PHPVerify\Project\Data\VerifiedProjectData;

/**
 * Finds states of objects that sequences of their verified public methods reach.
 *
 * The search is breadth-first and bounded, so it finds examples and never all reachable states.
 */
final readonly class SequenceExplorer
{
    /**
     * @param SetupMethodReader $methods Lists the methods to call.
     * @param InputGenerator $inputs Selects arguments.
     * @param StateEstablisher $states Establishes the state after each call.
     * @param RepetitionGuard $repetitions Rejects calls that may take too long.
     * @param GenerationLimitsPolicy $limits Longest sequence, most states and most arguments.
     */
    public function __construct(
        private SetupMethodReader $methods,
        private InputGenerator $inputs,
        private StateEstablisher $states,
        private RepetitionGuard $repetitions,
        private GenerationLimitsPolicy $limits,
    ) {}

    /**
     * Finds states different from given ones.
     *
     * @param ObjectType $type Class.
     * @param list<ObjectValue> $constructed Objects to start from.
     * @param LiteralsData $literals Literals of the function the objects are for.
     * @param VerifiedProjectData $project Verified project.
     * @param \Closure(list<TypeInterface>, LiteralsData): MaterialData $arguments Provides the objects methods are given.
     * @param VerifiedDeclarationData|null $exact Method that is not verified but whose paths are exact, so that the states after it are certain too; null for none.
     * @return StateSelectionData Objects in distinct states, those of shorter sequences first.
     */
    public function explore(ObjectType $type, array $constructed, LiteralsData $literals, VerifiedProjectData $project, \Closure $arguments, ?VerifiedDeclarationData $exact = null): StateSelectionData
    {
        $found = $notes = [];
        $complete = true;
        try {
            [$methods, $notes, $complete] = $this->methods->methods($type, $literals, $project, $arguments, $exact);
            $known = array_fill_keys(array_map(static fn (ObjectValue $object): string => $object->state(), $constructed), true);
            $limited = false;
            $sources = $constructed;
            for ($remaining = $methods === [] ? 0 : $this->limits->maxCalls(); $remaining > 0 && $sources !== []; --$remaining) {
                $quota = count($found) + (int) ceil(($this->limits->maxStates() - count($found)) / $remaining);
                $reached = [];
                foreach ($this->calls($sources, $methods) as [$method, $input]) {
                    if (count($found) >= $quota) {
                        $limited = true;
                        break;
                    }
                    try {
                        $object = $this->after($method, $input, $project);
                    } catch (UnestablishedException $exception) {
                        $notes[] = "Some states after {$type->name()}::{$method->method->name->toString()}() were not explored: {$exception->getMessage()}";
                        continue;
                    }
                    if (!isset($known[$object->state()])) {
                        $known[$object->state()] = true;
                        $reached[] = $found[] = $object;
                    }
                }
                $sources = $reached;
            }
            if ($limited) {
                $notes[] = "Further states of {$type->name()} were not explored: at most {$this->limits->maxStates()} are, a share of them for each length of a sequence.";
            } elseif ($sources !== [] && $methods !== []) {
                $notes[] = "States of {$type->name()} that need more than {$this->limits->maxCalls()} method calls were not explored.";
            }
        } catch (GenerationLimitException $exception) {
            $notes[] = "Further states of {$type->name()} were not explored. {$exception->getMessage()}";
        }

        return new StateSelectionData($found, array_values(array_unique($notes)), $complete);
    }

    /**
     * Lists calls of all methods on all objects: first each with its preferred arguments, then with further ones, so
     * that a limit affects all methods alike.
     *
     * @param list<ObjectValue> $objects Objects.
     * @param list<SetupMethodData> $methods Methods.
     * @return iterable<array{SetupMethodData, InputData}> Methods and arguments, the object among them.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    private function calls(array $objects, array $methods): iterable
    {
        $inputs = [];
        for ($turn = 0; $turn < $this->limits->maxSetups(); ++$turn) {
            foreach ($objects as $source => $object) {
                foreach ($methods as $index => $method) {
                    $inputs[$source][$index] ??= $this->inputs($method, $object);
                    if (isset($inputs[$source][$index][$turn])) {
                        yield [$method, $inputs[$source][$index][$turn]];
                    }
                }
            }
        }
    }

    /**
     * Selects arguments of a method.
     *
     * @param SetupMethodData $method Method.
     * @param ObjectValue $object Object to call it on.
     * @return list<InputData> Arguments with which it may return.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    private function inputs(SetupMethodData $method, ObjectValue $object): array
    {
        try {
            return $this->inputs->generate($method->exploration, $method->material, $this->limits->maxSetups(), $object)->inputs;
        } catch (UnsupportedException) {
            return [];
        }
    }

    /**
     * Establishes the state after a call.
     *
     * @param SetupMethodData $method Method.
     * @param InputData $input Arguments, the object among them.
     * @param VerifiedProjectData $project Verified project.
     * @return ObjectValue Object after the call.
     * @throws UnestablishedException When the call may take too long or its effect is not established.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    private function after(SetupMethodData $method, InputData $input, VerifiedProjectData $project): ObjectValue
    {
        $this->repetitions->admit($method->method, $input->values, $project);

        return $this->states->call($method->exploration, $method->method->name->toString(), $input);
    }
}
