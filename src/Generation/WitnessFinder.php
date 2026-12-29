<?php

declare(strict_types=1);

namespace PHPVerify\Generation;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Smt\PhpArraySmt;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\ArrayType;
use PHPVerify\Analysis\Type\NullableType;
use PHPVerify\Analysis\Type\ObjectType;
use PHPVerify\Generation\Data\MaterialData;
use PHPVerify\Generation\Exception\GenerationLimitException;
use PHPVerify\Generation\Exception\UnestablishedException;
use PHPVerify\Generation\Policy\CandidateValuePolicy;
use PHPVerify\Generation\Value\ArrayValue;
use PHPVerify\Generation\Value\ScalarValue;
use PHPVerify\Generation\Value\ValueInterface;
use PHPVerify\Verification\Data\ExplorationData;

/**
 * Finds arguments that satisfy the preconditions and a goal, such as the condition of one path.
 *
 * Every argument is the first candidate for which the rest can still be completed. Where there is none, the solver
 * proposes a value, which counts only once it is confirmed to satisfy the condition.
 */
class WitnessFinder
{
    /**
     * @param GenerationSolver $solver Decides which candidates are possible.
     * @param CandidateValuePolicy $candidates Values to try in order.
     * @param ValueProposer $values Proposes values where no candidate is possible.
     */
    public function __construct(private readonly GenerationSolver $solver, private readonly CandidateValuePolicy $candidates, private readonly ValueProposer $values) {}

    /**
     * Finds arguments.
     *
     * @param ExplorationData $exploration Explored function.
     * @param string $goal Boolean SMT condition the arguments must allow.
     * @param MaterialData $material Literals and objects to use.
     * @param array<string, ValueInterface> $fixed Arguments already chosen.
     * @return array<string, ValueInterface>|null Value of every parameter in declaration order; null when none was found.
     * @throws UnsupportedException When a parameter's type has no candidates.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    public function find(ExplorationData $exploration, string $goal, MaterialData $material, array $fixed = []): ?array
    {
        $parameters = $exploration->signature->parameters;
        $candidates = $this->candidatesFor(array_diff_key($parameters, $fixed), $material);
        $formula = SmtBuilder::and($exploration->precondition, $goal, ...$this->conditions($exploration, $fixed));
        $chosen = $this->uniformChoice($exploration, $formula, $candidates);
        if ($chosen === null && $candidates === [] && $fixed !== []) {
            return null;
        }
        $closed = array_filter($candidates, static fn (string $name): bool => ObjectType::of($parameters[$name]->sort) !== null, ARRAY_FILTER_USE_KEY);
        foreach ($chosen === null ? $closed + $candidates : [] as $name => $values) {
            unset($closed[$name]);
            $value = $this->firstPossible($exploration, SmtBuilder::and($formula, ...$this->alternatives($exploration, $closed)), $name, $values) ?? $this->proposed($exploration, $formula, $name, array_search($name, array_keys($parameters), true) ?: 0, $material);
            if ($value === null) {
                return null;
            }
            $fixed[$name] = $value;
            $formula = SmtBuilder::and($formula, $value->equals($parameters[$name], $exploration->entry));
        }

        return array_replace(array_intersect_key($parameters, $fixed + ($chosen ?? [])), $fixed, $chosen ?? []);
    }

    /**
     * Lists the candidates of parameters.
     *
     * @param array<string, ExpressionData> $parameters Symbolic parameters.
     * @param MaterialData $material Literals and objects to use.
     * @return array<string, list<ValueInterface>> Candidates by parameter name.
     * @throws UnsupportedException When a type has none.
     */
    private function candidatesFor(array $parameters, MaterialData $material): array
    {
        $candidates = [];
        foreach (array_keys($parameters) as $position => $name) {
            $candidates[$name] = $this->candidates->representative($parameters[$name]->sort, $position, $material);
        }

        return $candidates;
    }

    /**
     * Tries the most preferred candidates of all parameters together, which saves queries when little is required.
     *
     * @param ExplorationData $exploration Explored function.
     * @param string $formula Condition to satisfy.
     * @param array<string, list<ValueInterface>> $candidates Candidates by parameter name.
     * @return array<string, ValueInterface>|null Values, or null when these do not satisfy the condition.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    private function uniformChoice(ExplorationData $exploration, string $formula, array $candidates): ?array
    {
        if (in_array([], $candidates, true)) {
            return null;
        }
        $first = array_map(static fn (array $values): ValueInterface => $values[0], $candidates);

        return $this->solver->isSatisfiable($exploration->symbols, SmtBuilder::and($formula, ...$this->conditions($exploration, $first))) ? $first : null;
    }

    /**
     * Builds the conditions that objects chosen later are among the candidates, since there are no others.
     *
     * Values of other types are chosen after them, as solvers can propose further ones.
     *
     * @param ExplorationData $exploration Explored function.
     * @param array<string, list<ValueInterface>> $candidates Candidates by parameter name.
     * @return list<string> Boolean SMT conditions.
     */
    private function alternatives(ExplorationData $exploration, array $candidates): array
    {
        return array_map(
            static fn (string $name, array $values): string => SmtBuilder::or(...array_map(static fn (ValueInterface $value): string => $value->equals($exploration->signature->parameters[$name], $exploration->entry), $values)),
            array_keys($candidates),
            $candidates,
        );
    }

    /**
     * Finds the first candidate that satisfies a condition, by bisection.
     *
     * @param ExplorationData $exploration Explored function.
     * @param string $formula Condition to satisfy.
     * @param string $name Parameter name.
     * @param list<ValueInterface> $values Candidates in order.
     * @return ValueInterface|null First possible candidate, or null when none is known to be.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    private function firstPossible(ExplorationData $exploration, string $formula, string $name, array $values): ?ValueInterface
    {
        $possible = fn (array $some): bool => $some !== [] && $this->solver->isSatisfiable($exploration->symbols, SmtBuilder::and($formula, SmtBuilder::or(...array_map(
            static fn (ValueInterface $value): string => $value->equals($exploration->signature->parameters[$name], $exploration->entry),
            $some,
        ))));
        if (!$possible($values)) {
            return null;
        }
        while (count($values) > 1) {
            $half = array_slice($values, 0, intdiv(count($values), 2));
            $values = $possible($half) ? $half : array_slice($values, count($half));
        }

        return $values[0];
    }

    /**
     * Finds the smallest possible value when no candidate is possible, as for `$x % 1000 === 77` or the key of an element.
     *
     * An array of the least length has usual elements where these are possible.
     *
     * @param ExplorationData $exploration Explored function.
     * @param string $formula Boolean SMT condition.
     * @param string $name Parameter name.
     * @param int $position Its position, by which usual values differ.
     * @param MaterialData $material Literals and objects to use.
     * @return ValueInterface|null Value, or null when none was found.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    private function proposed(ExplorationData $exploration, string $formula, string $name, int $position, MaterialData $material): ?ValueInterface
    {
        $parameter = $exploration->signature->parameters[$name];
        $array = NullableType::innerOf($parameter->sort);
        try {
            if ($array instanceof ArrayType) {
                $present = $parameter->withoutNull();
                $length = $this->values->propose($exploration->symbols, $formula, new ExpressionData(SortEnum::Int, PhpArraySmt::count($present->term)));
                $usual = $this->firstPossible($exploration, $formula, $name, $this->candidates->arraysOf($array, $length instanceof ScalarValue ? (int) $length->value : 0, $position, $material));
                if ($usual !== null) {
                    return $usual;
                }
            }
            $value = self::written($this->values->propose($exploration->symbols, $formula, $parameter));
        } catch (UnestablishedException) {
            return null;
        }

        return $this->solver->isSatisfiable($exploration->symbols, SmtBuilder::and($formula, $value->equals($parameter, $exploration->entry))) ? $value : null;
    }

    /**
     * Gives arrays the next keys they have when written as literals.
     *
     * @param ValueInterface $value Proposed value.
     * @return ValueInterface Value as a test writes it.
     */
    private static function written(ValueInterface $value): ValueInterface
    {
        return $value instanceof ArrayValue ? ArrayValue::literal(array_map(self::written(...), $value->elements)) : $value;
    }

    /**
     * Builds the conditions that parameters have given values.
     *
     * @param ExplorationData $exploration Explored function.
     * @param array<string, ValueInterface> $values Values by parameter name.
     * @return list<string> Boolean SMT terms.
     */
    private function conditions(ExplorationData $exploration, array $values): array
    {
        return array_map(
            static fn (string $name, ValueInterface $value): string => $value->equals($exploration->signature->parameters[$name], $exploration->entry),
            array_keys($values),
            $values,
        );
    }
}
