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
use PHPVerify\Verification\Data\ExplorationData;

/**
 * Distinguishes the outcomes of a function: its paths, each divided by the branches of the conditional and logical
 * expressions giving the result and by the results of a finite type.
 *
 * The outcomes of a path exclude each other and together are the path. Their number grows with the size of the
 * returned expression only, since the operands of a logical expression are not combined with each other.
 */
final readonly class OutcomeReader
{
    /**
     * Lists the outcomes.
     *
     * @param ExplorationData $exploration Explored function.
     * @return array<string, string> Boolean SMT condition by description.
     */
    public function outcomes(ExplorationData $exploration): array
    {
        $outcomes = [];
        foreach ($exploration->returns as $index => $return) {
            $path = 'return path ' . ($index + 1);
            $results = $this->results($return->point->value);
            foreach ($results as [$condition, $result]) {
                $name = count($results) === 1 ? $path : "{$path}, {$result}";
                for ($number = 2, $unique = $name; isset($outcomes[$unique]); ++$number) {
                    $unique = "{$name} ({$number})";
                }
                $outcomes[$unique] = SmtBuilder::and($return->point->path, $condition);
            }
        }
        foreach ($exploration->throws as $index => $throw) {
            $outcomes['exceptional path ' . ($index + 1)] = $throw->point->path;
        }

        return $outcomes;
    }

    /**
     * Lists the paths that return, undivided.
     *
     * @param ExplorationData $exploration Explored function.
     * @return array<string, string> Boolean SMT condition by description.
     */
    public function returnPaths(ExplorationData $exploration): array
    {
        $paths = [];
        foreach ($exploration->returns as $index => $return) {
            $paths['return path ' . ($index + 1)] = $return->point->path;
        }

        return $paths;
    }

    /**
     * Lists the conditions under which an outcome is about to change: every order comparison it depends on is just met or just missed.
     *
     * Comparisons with the limits of integers are left out; they tell where arithmetic overflows.
     *
     * @param string $outcome Boolean SMT condition of the outcome.
     * @param string $about Term that a comparison must contain; the empty string for all.
     * @param bool $relations Whether to leave out comparisons with a constant, whose neighbours are boundary values of the parameters anyway.
     * @param string|null $allocated SMT term of the next reference, whose comparisons tell nothing about values; null without objects.
     * @return list<string> Distinct Boolean SMT conditions.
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
                $edges[] = SmtBuilder::and($outcome, SmtBuilder::apply('=', $upper, $distance === 0 ? $lower : SmtBuilder::apply('+', $lower, '1')));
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
     * @return list<array{string, string}> Condition and description of each.
     */
    private function results(ExpressionData $value): array
    {
        $type = $value->sort;
        if ($type->equals(SortEnum::Bool)) {
            return [
                ...array_map(static fn (string $condition): array => [$condition, 'true'], $this->ways($value->term, true)),
                ...array_map(static fn (string $condition): array => [$condition, 'false'], $this->ways($value->term, false)),
            ];
        }
        $results = [];
        foreach ($this->branches($value->term) as $index => [$condition, $term]) {
            foreach ($this->values(new ExpressionData($type, $term)) as [$restriction, $result]) {
                $results[] = [SmtBuilder::and($condition, $restriction), $result ?? 'branch ' . ($index + 1)];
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
            return $this->results($value);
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
     * @return list<string> Boolean SMT conditions that exclude each other; empty for the opposite literal.
     */
    private function ways(string $term, bool $value): array
    {
        $parts = SmtTerm::parts($term);
        $operands = array_slice($parts, 1);

        return match (true) {
            $term === SmtBuilder::true(), $term === SmtBuilder::false() => ($term === SmtBuilder::true()) === $value ? [SmtBuilder::true()] : [],
            PhpArraySmt::isPresence($term) => [$value ? $term : SmtBuilder::not($term)],
            $parts[0] === 'not' => $this->ways($operands[0], !$value),
            $parts[0] === 'and' && !$value, $parts[0] === 'or' && $value => $this->deciding($operands, $value),
            $parts[0] === 'ite' => [
                ...array_map(static fn (string $way): string => SmtBuilder::and($operands[0], $way), $this->ways($operands[1], $value)),
                ...array_map(static fn (string $way): string => SmtBuilder::and(SmtBuilder::not($operands[0]), $way), $this->ways($operands[2], $value)),
            ],
            $parts[0] === 'let' => array_map(static fn (string $way): string => SmtTerm::rebind($term, $way), $this->ways($operands[1], $value)),
            default => [$value ? $term : SmtBuilder::not($term)],
        };
    }

    /**
     * Lists the ways in which the first operand with a value decides a conjunction or disjunction.
     *
     * @param list<string> $operands Boolean SMT terms in evaluation order.
     * @param bool $value Value of the operand that decides.
     * @return list<string> Boolean SMT conditions.
     */
    private function deciding(array $operands, bool $value): array
    {
        $ways = $before = [];
        foreach ($operands as $operand) {
            array_push($ways, ...array_map(static fn (string $way): string => SmtBuilder::and(...[...$before, $way]), $this->ways($operand, $value)));
            $before[] = $value ? SmtBuilder::not($operand) : $operand;
        }

        return $ways;
    }
}
