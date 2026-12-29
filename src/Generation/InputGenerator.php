<?php

declare(strict_types=1);

namespace PHPVerify\Generation;

use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\ObjectType;
use PHPVerify\Generation\Data\InputData;
use PHPVerify\Generation\Data\InputSelectionData;
use PHPVerify\Generation\Data\MaterialData;
use PHPVerify\Generation\Data\OutcomeCoverageData;
use PHPVerify\Generation\Enum\CoverageEnum;
use PHPVerify\Generation\Exception\GenerationLimitException;
use PHPVerify\Generation\Policy\CandidateValuePolicy;
use PHPVerify\Generation\Policy\GenerationLimitsPolicy;
use PHPVerify\Generation\Value\ObjectValue;
use PHPVerify\Generation\Value\ScalarValue;
use PHPVerify\Generation\Value\ValueInterface;
use PHPVerify\Solver\SolverStatus;
use PHPVerify\Verification\Data\ExplorationData;

/**
 * Selects inputs of a function: one for each outcome found feasible, then those at which an outcome is about to change, then the boundary values of every parameter.
 *
 * The outcomes are symbolic, so inputs for all of them do not cover every execution of the function.
 */
class InputGenerator
{
    /** Most arguments tried for an outcome that callees or loops may prevent. */
    private const int ATTEMPTS = 4;

    /**
     * @param GenerationSolver $solver Decides feasibility within the limits.
     * @param GenerationLimitsPolicy $limits Most inputs.
     * @param CandidateValuePolicy $candidates Values to try.
     * @param WitnessFinder $witnesses Finds the arguments that reach a goal.
     * @param OutcomeReader $outcomes Distinguishes the outcomes to reach.
     */
    public function __construct(
        private readonly GenerationSolver $solver,
        private readonly GenerationLimitsPolicy $limits,
        private readonly CandidateValuePolicy $candidates,
        private readonly WitnessFinder $witnesses,
        private readonly OutcomeReader $outcomes = new OutcomeReader(),
    ) {}

    /**
     * Selects inputs.
     *
     * @param ExplorationData $exploration Explored function.
     * @param MaterialData $material Literals and objects to use.
     * @param int|null $limit Most inputs, or null for the limit of the policy.
     * @param ObjectValue|null $receiver Object to call the method on, for which only calls that may return are sought; null selects one too.
     * @return InputSelectionData Distinct inputs, all satisfying the preconditions, in a reproducible order.
     * @throws UnsupportedException When a parameter's type has no supported values.
     * @throws GenerationLimitException When a limit is exceeded and the receiver is given; otherwise it is noted.
     */
    public function generate(ExplorationData $exploration, MaterialData $material, ?int $limit = null, ?ObjectValue $receiver = null): InputSelectionData
    {
        $fixed = $receiver === null ? [] : ['this' => $receiver];
        $limit ??= $this->limits->maxInputs();
        $inputs = $notes = $coverage = $missed = [];
        $outcomes = $receiver === null ? $this->outcomes->outcomes($exploration) : $this->outcomes->returnPaths($exploration);
        try {
            foreach ($outcomes as $purpose => $condition) {
                if (count($inputs) >= $limit) {
                    $notes[] = "Further outcomes were not tried: the limit of {$limit} inputs was reached.";
                    break;
                }
                $found = $this->first($exploration, $material, $fixed, $condition, array_diff_key($outcomes, [$purpose => true]));
                if ($found !== null) {
                    $input = self::add($inputs, new InputData($found[0], $purpose));
                    $coverage[$purpose] = $found[1] ? new OutcomeCoverageData($purpose, CoverageEnum::Covered, $input) : new OutcomeCoverageData($purpose, CoverageEnum::Unresolved);
                } elseif ($this->solver->check($exploration->symbols, SmtBuilder::and($exploration->precondition, $condition))->status !== SolverStatus::Unsatisfiable) {
                    $notes[] = "No input found for the {$purpose}.";
                    $missed[$purpose] = $condition;
                } else {
                    $coverage[$purpose] = new OutcomeCoverageData($purpose, CoverageEnum::Unreachable);
                }
            }
            $bases = array_values($inputs);
            if ($receiver === null) {
                $this->addEdges($inputs, $notes, $missed, $exploration, $material, $outcomes, $coverage, $limit);
            }
            foreach ($bases === [] ? [] : $this->boundaries($exploration, $material, $bases[0], $fixed) as $turn => [$name, $value]) {
                if (count($inputs) >= $limit) {
                    $notes[] = "Further boundary values were not tried: the limit of {$limit} inputs was reached.";
                    break;
                }
                $values = $this->atBoundary($exploration, $material, $bases[$turn % count($bases)], [...$fixed, $name => $value]);
                if ($values !== null) {
                    self::add($inputs, new InputData($values, 'boundary value ' . ($value instanceof ObjectValue ? $value->describe() : $value->code()) . " of \${$name}"));
                }
            }
        } catch (GenerationLimitException $exception) {
            if ($receiver !== null) {
                throw $exception;
            }
            $notes[] = 'Further inputs were not tried. ' . $exception->getMessage();
        }

        return new InputSelectionData(
            array_values($inputs),
            $notes,
            array_map(static fn (string $purpose): OutcomeCoverageData => $coverage[$purpose] ?? new OutcomeCoverageData($purpose, CoverageEnum::Unresolved), array_keys($outcomes)),
            $missed,
        );
    }

    /**
     * Adds inputs at which an outcome is about to change: one for each such condition, then more for those about the receiver's state.
     *
     * The latter are met again in every state of the receiver, starting with the states the most method calls reach,
     * since only these tell a state that was built up from one that was replaced. They take at most half of what the
     * limit leaves, so that the boundary values of the parameters keep their share.
     *
     * @param array<string, InputData> $inputs Inputs by description, which are added to.
     * @param list<string> $notes Notes, which are added to.
     * @param array<string, string> $missed Conditions that no input meets by description, which are added to.
     * @param ExplorationData $exploration Explored function.
     * @param MaterialData $material Literals and objects to use.
     * @param array<string, string> $outcomes Boolean SMT condition by description.
     * @param array<string, OutcomeCoverageData> $coverage What is known about them.
     * @param int $limit Most inputs.
     * @throws UnsupportedException When a parameter's type has no supported values.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    private function addEdges(array &$inputs, array &$notes, array &$missed, ExplorationData $exploration, MaterialData $material, array $outcomes, array $coverage, int $limit): void
    {
        foreach ($this->edges($exploration, $outcomes, $coverage) as $purpose => $edge) {
            if (count($inputs) >= $limit) {
                $notes[] = "Further boundaries of outcomes were not tried: the limit of {$limit} inputs was reached.";

                return;
            }
            if ($this->isMet($exploration, $inputs, $edge)) {
                continue;
            }
            $values = $this->witnesses->find($exploration, $edge, $material);
            if ($values !== null) {
                self::add($inputs, new InputData($values, $purpose));
            } elseif ($this->solver->isSatisfiable($exploration->symbols, SmtBuilder::and($exploration->precondition, $edge))) {
                $missed[$purpose . ' (' . (count($missed) + 1) . ')'] = $edge;
            }
        }
        $subject = $exploration->signature->parameters['this'] ?? null;
        $states = $subject === null ? [] : $material->objects[ObjectType::of($subject->sort)?->key] ?? [];
        usort($states, static fn (ObjectValue $left, ObjectValue $right): int => count($right->calls) <=> count($left->calls));
        $share = intdiv(count($inputs) + $limit, 2);
        foreach ($states as $state) {
            foreach ($this->edges($exploration, $outcomes, $coverage, $subject->term) as $purpose => $edge) {
                if (count($inputs) >= $share) {
                    return;
                }
                $values = $this->witnesses->find($exploration, $edge, $material, ['this' => $state]);
                if ($values !== null) {
                    self::add($inputs, new InputData($values, $purpose));
                }
            }
        }
    }

    /**
     * Lists the conditions under which the covered outcomes and the preconditions are about to change, one of each in turn.
     *
     * @param ExplorationData $exploration Explored function.
     * @param array<string, string> $outcomes Boolean SMT condition by description.
     * @param array<string, OutcomeCoverageData> $coverage What is known about them.
     * @param string $about Term the changing comparison must contain; the empty string for all.
     * @return iterable<string, string> Boolean SMT condition by description, which may repeat.
     */
    private function edges(ExplorationData $exploration, array $outcomes, array $coverage, string $about = ''): iterable
    {
        $edges = [];
        foreach ($outcomes as $purpose => $condition) {
            if (($coverage[$purpose] ?? null)?->coverage === CoverageEnum::Covered) {
                $edges[$purpose] = $this->outcomes->edges($condition, $about, allocated: $exploration->entry?->next);
            }
        }
        $edges['preconditions'] = $this->outcomes->edges($exploration->precondition, $about, true, $exploration->entry?->next);
        for ($index = 0; $index < max(array_map(count(...), $edges)); ++$index) {
            foreach ($edges as $purpose => $conditions) {
                if (isset($conditions[$index])) {
                    yield "boundary of the {$purpose}" => $conditions[$index];
                }
            }
        }
    }

    /**
     * Tells whether one of the inputs already meets a condition.
     *
     * @param ExplorationData $exploration Explored function.
     * @param array<string, InputData> $inputs Inputs.
     * @param string $condition Boolean SMT condition.
     * @return bool Whether one may; the inputs need no further one then.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    private function isMet(ExplorationData $exploration, array $inputs, string $condition): bool
    {
        $any = SmtBuilder::or(...array_values(array_map(static fn (InputData $input): string => $input->matches($exploration), $inputs)));

        return $this->solver->isSatisfiable($exploration->symbols, SmtBuilder::and($exploration->precondition, $condition, $any));
    }

    /**
     * Finds arguments with which a call certainly has an outcome, or else ones with which it may.
     *
     * @param ExplorationData $exploration Explored function.
     * @param MaterialData $material Literals and objects to use.
     * @param array<string, ValueInterface> $fixed Arguments that do not vary.
     * @param string $condition Boolean SMT condition of the outcome.
     * @param array<string, string> $others Boolean SMT condition of every other outcome.
     * @return array{array<string, ValueInterface>, bool}|null Arguments and whether they are certain, or null when none were found.
     * @throws UnsupportedException When a parameter's type has no supported values.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    private function first(ExplorationData $exploration, MaterialData $material, array $fixed, string $condition, array $others): ?array
    {
        $first = null;
        for ($attempt = 0; $attempt < self::ATTEMPTS; ++$attempt) {
            $values = $this->witnesses->find($exploration, $condition, $material, $fixed);
            if ($values === null) {
                break;
            }
            $first ??= $values;
            $input = new InputData($values, '');
            if ($this->isCertain($exploration, $input, $others)) {
                return [$values, true];
            }
            $condition = SmtBuilder::and($condition, SmtBuilder::not($input->matches($exploration)));
        }

        return $first === null ? null : [$first, false];
    }

    /**
     * Tells whether a call certainly has the outcome it was chosen for, which it need not where the contracts of callees or loops allow several.
     *
     * What such a contract leaves open about an outcome, as the exact value a callee returns, does not matter as long
     * as no other outcome is possible: every call has one of them.
     *
     * @param ExplorationData $exploration Explored function.
     * @param InputData $input Arguments that may have the outcome.
     * @param array<string, string> $others Boolean SMT condition of every other outcome.
     * @return bool True when no other outcome is possible.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    private function isCertain(ExplorationData $exploration, InputData $input, array $others): bool
    {
        return $exploration->abstractions === []
            || $this->solver->check($exploration->symbols, SmtBuilder::and($exploration->precondition, $input->matches($exploration), SmtBuilder::or(...array_values($others))))->status === SolverStatus::Unsatisfiable;
    }

    /**
     * Lists the boundary values of the parameters, taking one of each in turn so that a limit affects all alike.
     *
     * An integer's boundaries include the values around the other integer arguments of the base input.
     *
     * @param ExplorationData $exploration Explored function.
     * @param MaterialData $material Literals and objects to use.
     * @param InputData $base Input whose other arguments are kept where possible.
     * @param array<string, ValueInterface> $fixed Arguments that do not vary.
     * @return iterable<array{string, ValueInterface}> Parameter names and values.
     * @throws UnsupportedException When a type has no supported values.
     */
    private function boundaries(ExplorationData $exploration, MaterialData $material, InputData $base, array $fixed): iterable
    {
        $values = [];
        foreach (array_diff_key($exploration->signature->parameters, $fixed) as $name => $parameter) {
            $others = $parameter->sort->equals(SortEnum::Int) ? $this->nearOthers($base, $name) : [];
            $values[$name] = [...$others, ...$this->candidates->boundary($parameter->sort, $material)];
        }
        for ($index = 0; $index < max([0, ...array_map(count(...), $values)]); ++$index) {
            foreach ($values as $name => $candidates) {
                if (isset($candidates[$index])) {
                    yield [$name, $candidates[$index]];
                }
            }
        }
    }

    /**
     * Lists the values at and next to the other integer arguments of an input.
     *
     * @param InputData $base Input.
     * @param string $name Parameter whose values are listed.
     * @return list<ScalarValue> Values.
     */
    private function nearOthers(InputData $base, string $name): array
    {
        $near = [];
        foreach (array_diff_key($base->values, [$name => true]) as $other) {
            if ($other instanceof ScalarValue && is_int($other->value)) {
                array_push($near, ...array_filter([$other->value, $other->value + 1, $other->value - 1], is_int(...)));
            }
        }

        return array_map(static fn (int $value): ScalarValue => new ScalarValue($value), array_values(array_unique($near)));
    }

    /**
     * Completes a boundary value to an input, keeping the base input's other arguments where possible.
     *
     * @param ExplorationData $exploration Explored function.
     * @param MaterialData $material Literals and objects to use.
     * @param InputData $base Base input.
     * @param array<string, ValueInterface> $fixed Boundary value by parameter name, with the arguments that do not vary.
     * @return array<string, ValueInterface>|null Arguments, or null when the preconditions exclude the value or none was found.
     * @throws UnsupportedException When a type has no supported values.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    private function atBoundary(ExplorationData $exploration, MaterialData $material, InputData $base, array $fixed): ?array
    {
        $kept = new InputData([...$base->values, ...$fixed], '');
        $required = fn (string $condition): bool => $this->solver->isSatisfiable($exploration->symbols, SmtBuilder::and($exploration->precondition, $condition));

        return match (true) {
            $required($kept->matches($exploration)) => $kept->values,
            count($base->values) === count($fixed), !$required((new InputData($fixed, ''))->matches($exploration)) => null,
            default => $this->witnesses->find($exploration, SmtBuilder::true(), $material, $fixed),
        };
    }

    /**
     * Adds an input unless the same arguments are already present.
     *
     * @param array<string, InputData> $inputs Inputs by description.
     * @param InputData $input Input.
     * @return InputData Input with these arguments among the inputs.
     */
    private static function add(array &$inputs, InputData $input): InputData
    {
        return $inputs[$input->describe()] ??= $input;
    }
}
