<?php

declare(strict_types=1);

namespace PHPVerify\Generation;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Smt\PhpArraySmt;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Smt\SmtTerm;
use PHPVerify\Analysis\Type\EnumType;
use PHPVerify\Analysis\Type\NullableType;
use PHPVerify\Generation\Data\OutcomeData;
use PHPVerify\Verification\Data\ExplorationData;

/**
 * Distinguishes the outcomes of a function: its paths, each divided by the branches of the conditional and logical
 * expressions giving the result and by the results of a finite type. Conditions that several operands can decide are
 * divided too: `!$empty && $size > $free` is false for either operand, and one test cannot show both.
 *
 * The outcomes of a path exclude each other and together are the path. Their number grows with the size of the
 * expressions only: an operand is sought deciding alone, not in every combination with the others.
 */
final readonly class OutcomeReader
{
    /**
     * Lists the outcomes, followed by the operands that decide conditions on the way to them.
     *
     * @param ExplorationData $exploration Explored function.
     * @return array<string, OutcomeData> Outcomes by description.
     */
    public function outcomes(ExplorationData $exploration): array
    {
        $outcomes = [];
        foreach ($exploration->returns as $index => $return) {
            $path = 'return path ' . ($index + 1);
            $isBoolean = $return->point->value->sort->equals(SortEnum::Bool);
            $results = $this->results($return->point->value);
            foreach ($results as [$condition, $result, $alone, $operand]) {
                $name = count($results) === 1 ? $path : "{$path}, {$result}";
                for ($number = 2, $unique = $name; isset($outcomes[$unique]); ++$number) {
                    $unique = "{$name} ({$number})";
                }
                $value = $return->point->value->term;
                $outcomes[$unique] = $isBoolean && $alone !== $condition && $this->isAboutInputs($alone, $exploration)
                    ? new OutcomeData(SmtBuilder::and($return->point->path, $condition), SmtBuilder::and($return->point->path, $alone), $operand, SmtBuilder::and($return->point->path, $result === 'true' ? SmtBuilder::not($value) : $value))
                    : new OutcomeData(SmtBuilder::and($return->point->path, $condition));
            }
        }
        foreach ($exploration->throws as $index => $throw) {
            $outcomes['exceptional path ' . ($index + 1)] = new OutcomeData($throw->point->path);
        }

        return [...$outcomes, ...$this->decisions($outcomes, $exploration)];
    }

    /**
     * Lists the operands that decide the conditions between outcomes.
     *
     * What all paths assume, such as the contracts of callees, separates none and is left out. Conditions about results
     * of calls or about loops are not divided.
     *
     * @param array<string, OutcomeData> $outcomes Outcomes by description.
     * @param ExplorationData $exploration Explored function.
     * @return array<string, OutcomeData> Decisions by description, in the order of the paths.
     */
    private function decisions(array $outcomes, ExplorationData $exploration): array
    {
        $literals = array_map(static fn (OutcomeData $outcome): array => SmtTerm::literals($outcome->condition), $outcomes);
        $required = array_map(self::keys(...), $literals);
        $found = [];
        foreach ($literals as $purpose => $conditions) {
            foreach ($conditions as $position => [$term, $holds]) {
                $ways = in_array(SmtTerm::parts($term)[0], ['and', 'or', 'ite', 'let'], true) && $this->isAboutInputs($term, $exploration) ? $this->ways($term, $holds) : [];
                if (count($ways) < 2 || !$this->separates($term, $holds, $outcomes, $required)) {
                    continue;
                }
                $before = SmtBuilder::and(...array_map(static fn (array $literal): string => $literal[1] ? $literal[0] : SmtBuilder::not($literal[0]), array_slice($conditions, 0, $position)));
                $key = "{$before} {$term}";
                $found[$key][$holds ? 'true' : 'false'] ??= [$ways, $before, SmtBuilder::and($before, $holds ? SmtBuilder::not($term) : $term), []];
                $found[$key][$holds ? 'true' : 'false'][3][] = $purpose;
            }
        }
        $decisions = [];
        foreach (array_values($found) as $index => $values) {
            foreach ($values as $value => [$ways, $before, $flipped, $purposes]) {
                foreach ($ways as $position => [$condition, $alone, $operand]) {
                    $decisions['operand ' . ($position + 1) . ' making condition ' . ($index + 1) . " {$value}"] = new OutcomeData(SmtBuilder::and($before, $condition), SmtBuilder::and($before, $alone), $operand, $flipped, $purposes);
                }
            }
        }

        return $decisions;
    }

    /**
     * Tells whether a condition that one outcome requires is one that the code tests: another outcome requires its opposite, or depends on it without requiring it.
     *
     * @param string $term Boolean SMT term.
     * @param bool $holds Value the outcome requires.
     * @param array<string, OutcomeData> $outcomes Outcomes by description.
     * @param array<string, array<string, true>> $required Conditions that each outcome requires, as {@see keys()} indexes them.
     * @return bool False for an assumption.
     */
    private function separates(string $term, bool $holds, array $outcomes, array $required): bool
    {
        $same = self::keys([[$term, $holds]]);
        $opposite = self::keys(SmtTerm::literals($term, !$holds));
        foreach ($required as $purpose => $conditions) {
            if (array_diff_key($opposite, $conditions) === [] || (array_diff_key($same, $conditions) !== [] && str_contains($outcomes[$purpose]->condition, $term))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Indexes conditions with their values.
     *
     * @param list<array{string, bool}> $literals Terms and values.
     * @return array<string, true> Set of both.
     */
    private static function keys(array $literals): array
    {
        return array_fill_keys(array_map(static fn (array $literal): string => ($literal[1] ? '' : '!') . $literal[0], $literals), true);
    }

    /**
     * Tells whether a condition is decided by the arguments and the objects at entry alone.
     *
     * @param string $condition Boolean SMT term.
     * @param ExplorationData $exploration Explored function.
     * @return bool False when it uses a constant for a result of a call or a loop.
     */
    private function isAboutInputs(string $condition, ExplorationData $exploration): bool
    {
        $entry = $exploration->entry?->base;
        $inputs = array_map(static fn (ExpressionData $parameter): string => $parameter->term, $exploration->signature->parameters);
        foreach (array_intersect(SmtTerm::names($condition), array_keys($exploration->symbols)) as $name) {
            if (!in_array($name, $inputs, true) && ($entry === null || preg_match('/^' . preg_quote($entry, '/') . '\.(?!\d)/', $name) !== 1)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Lists the paths that return, undivided.
     *
     * @param ExplorationData $exploration Explored function.
     * @return array<string, OutcomeData> Outcomes by description.
     */
    public function returnPaths(ExplorationData $exploration): array
    {
        $paths = [];
        foreach ($exploration->returns as $index => $return) {
            $paths['return path ' . ($index + 1)] = new OutcomeData($return->point->path);
        }

        return $paths;
    }

    /**
     * Lists the equalities under which an outcome is about to change: every order comparison it depends on is just met or just missed.
     *
     * Comparisons with the limits of integers are left out; they tell where arithmetic overflows.
     *
     * @param string $outcome Boolean SMT condition of the outcome.
     * @param string $about Term that a comparison must contain; the empty string for all.
     * @param bool $relations Whether to leave out comparisons with a constant, whose neighbours are boundary values of the parameters anyway.
     * @param string|null $allocated SMT term of the next reference, whose comparisons tell nothing about values; null without objects.
     * @return list<string> Distinct Boolean SMT conditions to add to that of the outcome.
     */
    public function edges(string $outcome, string $about = '', bool $relations = false, ?string $allocated = null): array
    {
        $edges = [];
        $limits = [SmtBuilder::integer(PHP_INT_MIN), SmtBuilder::integer(PHP_INT_MAX)];
        foreach ([...SmtTerm::literals($outcome), ...$this->atoms($outcome, true)] as [$term, $holds]) {
            $parts = SmtTerm::parts($term);
            $distance = match ($parts[0]) {
                '<=', '>=' => $holds ? 0 : 1,
                '<', '>' => $holds ? 1 : 0,
                default => null,
            };
            if ($distance !== null && count($parts) === 3 && str_contains($term, $about) && !str_contains($term, '(arr_pos ') && ($allocated === null || !str_contains($term, $allocated)) && array_intersect($parts, $limits) === [] && !($relations && array_filter($parts, SmtTerm::isInteger(...)) !== [])) {
                $upper = in_array($parts[0], ['>', '>='], true) === $holds ? $parts[1] : $parts[2];
                $lower = $upper === $parts[1] ? $parts[2] : $parts[1];
                $edges[] = SmtBuilder::apply('=', $upper, $distance === 0 ? $lower : SmtBuilder::apply('+', $lower, '1'));
            }
        }

        return array_values(array_unique($edges));
    }

    /**
     * Lists the conditions a Boolean term is made of, each with the value by which it contributes to a value of the term.
     *
     * Other than for literals, that value need not be certain: after a refusal of `!$empty && $size > $free`, the size may
     * fit or there is nothing yet.
     *
     * @param string $term Boolean SMT term.
     * @param bool $holds Value of the term.
     * @return list<array{string, bool}> Conditions and values.
     */
    private function atoms(string $term, bool $holds): array
    {
        $parts = SmtTerm::parts($term);
        $operands = array_slice($parts, 1);

        return match ($parts[0]) {
            'not' => $this->atoms($operands[0], !$holds),
            'and', 'or' => array_merge(...array_map(fn (string $operand): array => $this->atoms($operand, $holds), $operands)),
            'let' => array_map(static fn (array $atom): array => [SmtTerm::rebind($term, $atom[0]), $atom[1]], $this->atoms($operands[1], $holds)),
            default => [[$term, $holds]],
        };
    }

    /**
     * Lists the results of a returned value.
     *
     * @param ExpressionData $value Returned value.
     * @return list<array{string, string, string, string}> Condition and description of each, the condition that one operand alone decides, and that operand.
     */
    private function results(ExpressionData $value): array
    {
        $type = $value->sort;
        if ($type->equals(SortEnum::Bool)) {
            return [
                ...array_map(static fn (array $way): array => [$way[0], 'true', $way[1], $way[2]], $this->ways($value->term, true)),
                ...array_map(static fn (array $way): array => [$way[0], 'false', $way[1], $way[2]], $this->ways($value->term, false)),
            ];
        }
        $results = [];
        foreach ($this->branches($value->term) as $index => [$condition, $term]) {
            foreach ($this->values(new ExpressionData($type, $term)) as [$restriction, $result]) {
                $whole = SmtBuilder::and($condition, $restriction);
                $results[] = [$whole, $result ?? 'branch ' . ($index + 1), $whole, $whole];
            }
        }

        return $results;
    }

    /**
     * Divides a value of a finite or nullable type by its values.
     *
     * @param ExpressionData $value Value of one branch.
     * @return list<array{string, string|null}> Condition and description of each; the description is null when the value is not divided.
     */
    private function values(ExpressionData $value): array
    {
        $type = $value->sort;
        if ($type instanceof NullableType) {
            $null = SmtBuilder::null($type->smtSort());
            if ($value->term === $null) {
                return [[SmtBuilder::true(), 'null']];
            }
            $present = SmtTerm::present($value->term, $type->smtSort());
            if ($present !== null) {
                return $this->values(new ExpressionData($type->inner, $present));
            }

            return [
                [$type->nullness($value->term), 'null'],
                ...array_map(
                    static fn (array $inner): array => [SmtBuilder::and(SmtBuilder::not($type->nullness($value->term)), $inner[0]), $inner[1] ?? 'not null'],
                    $this->values($type->withoutNull($value)),
                ),
            ];
        }
        if ($type->equals(SortEnum::Bool)) {
            return array_map(static fn (array $result): array => [$result[0], $result[1]], $this->results($value));
        }
        if (!$type instanceof EnumType) {
            return [[SmtBuilder::true(), null]];
        }
        $cases = [];
        foreach (array_keys($type->model->cases) as $position => $name) {
            $case = SmtBuilder::integer($position);
            if ($value->term === $case) {
                return [[SmtBuilder::true(), (string) $name]];
            }
            $cases[] = [$type->identical($value->term, $case), (string) $name];
        }

        return $cases === [] ? [[SmtBuilder::true(), null]] : $cases;
    }

    /**
     * Lists the branches of a conditional term.
     *
     * @param string $term SMT term.
     * @return list<array{string, string}> Condition and value of each.
     */
    private function branches(string $term): array
    {
        $parts = SmtTerm::parts($term);

        return match (true) {
            $parts[0] === 'ite' => [
                ...array_map(static fn (array $branch): array => [SmtBuilder::and($parts[1], $branch[0]), $branch[1]], $this->branches($parts[2])),
                ...array_map(static fn (array $branch): array => [SmtBuilder::and(SmtBuilder::not($parts[1]), $branch[0]), $branch[1]], $this->branches($parts[3])),
            ],
            $parts[0] === 'let' => array_map(static fn (array $branch): array => [SmtTerm::rebind($term, $branch[0]), SmtTerm::rebind($term, $branch[1])], $this->branches($parts[2])),
            default => [[SmtBuilder::true(), $term]],
        };
    }

    /**
     * Lists the ways in which a Boolean term gets a value, one for each operand that decides it.
     *
     * @param string $term Boolean SMT term.
     * @param bool $value Value.
     * @return list<array{string, string, string}> Boolean SMT conditions that exclude each other, each with a stronger one, under which no later operand would decide the same, and with the operand; empty for the opposite literal.
     */
    private function ways(string $term, bool $value): array
    {
        $parts = SmtTerm::parts($term);
        $operands = array_slice($parts, 1);
        $under = static fn (string $condition, array $ways): array => array_map(static fn (array $way): array => [SmtBuilder::and($condition, $way[0]), SmtBuilder::and($condition, $way[1]), $way[2]], $ways);
        $whole = $value ? $term : SmtBuilder::not($term);

        return match (true) {
            $term === SmtBuilder::true(), $term === SmtBuilder::false() => ($term === SmtBuilder::true()) === $value ? [[SmtBuilder::true(), SmtBuilder::true(), $term]] : [],
            PhpArraySmt::isPresence($term) => [[$whole, $whole, $term]],
            $parts[0] === 'not' => $this->ways($operands[0], !$value),
            $parts[0] === 'and' && !$value, $parts[0] === 'or' && $value => $this->deciding($operands, $value),
            $parts[0] === 'ite' => [...$under($operands[0], $this->ways($operands[1], $value)), ...$under(SmtBuilder::not($operands[0]), $this->ways($operands[2], $value))],
            $parts[0] === 'let' => array_map(static fn (array $way): array => array_map(static fn (string $body): string => SmtTerm::rebind($term, $body), $way), $this->ways($operands[1], $value)),
            default => [[$whole, $whole, $term]],
        };
    }

    /**
     * Lists the ways in which the first operand with a value decides a conjunction or disjunction.
     *
     * @param list<string> $operands Boolean SMT terms in evaluation order.
     * @param bool $value Value of the operand that decides.
     * @return list<array{string, string, string}> Boolean SMT conditions, the stronger ones and the operands.
     */
    private function deciding(array $operands, bool $value): array
    {
        $ways = [];
        $others = array_map(static fn (string $operand): string => $value ? SmtBuilder::not($operand) : $operand, $operands);
        foreach ($operands as $position => $operand) {
            foreach ($this->ways($operand, $value) as [$condition, $alone, $decisive]) {
                $before = array_slice($others, 0, $position);
                $ways[] = [SmtBuilder::and(...[...$before, $condition]), SmtBuilder::and(...[...$before, $alone, ...array_slice($others, $position + 1)]), $decisive];
            }
        }

        return $ways;
    }
}
