<?php

declare(strict_types=1);

namespace PHPVerify\Verification;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\HeapData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Smt\PhpArraySmt;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\ArrayType;
use PHPVerify\Analysis\Type\NullableType;
use PHPVerify\Analysis\Type\ObjectType;
use PHPVerify\Analysis\Value\ModelReader;
use PHPVerify\Analysis\Value\ScalarValue;
use PHPVerify\Solver\Solver;
use PHPVerify\Verification\Data\ExplorationData;

/**
 * Writes the inputs of a counterexample as PHP values: the arguments, and the properties of the objects among them.
 */
final readonly class CounterexampleReader
{
    private const string SYMBOL = 'cx!';

    /**
     * @param Solver $solver Evaluates the inputs in a counterexample.
     * @param ModelReader $models Reads the values.
     */
    public function __construct(private Solver $solver, private ModelReader $models = new ModelReader()) {}

    /**
     * Reads the inputs of one counterexample.
     *
     * @param ExplorationData $exploration Explored function.
     * @param string $violation Boolean SMT condition the counterexample satisfies, with the preconditions.
     * @return array<string, string> PHP code of the value by expression, such as `$this->size`; values that cannot be written are left out.
     */
    public function read(ExplorationData $exploration, string $violation): array
    {
        $inputs = $this->inputs($exploration->signature->parameters, $exploration->entry);
        $terms = $symbols = $equations = [];
        foreach ($inputs as [$input, $missing]) {
            $inner = $input->withoutNull();
            array_push(
                $terms,
                new ExpressionData(SortEnum::Bool, $missing),
                new ExpressionData(SortEnum::Bool, $input->sort->nullness($input->term)),
                $inner->sort instanceof ArrayType ? new ExpressionData(SortEnum::Int, PhpArraySmt::count($inner->term)) : $inner,
            );
        }
        foreach ($terms as $index => $term) {
            $symbols[self::SYMBOL . $index] = $term->sort->smtSort();
            $equations[] = SmtBuilder::apply('=', self::SYMBOL . $index, $term->term);
        }
        $model = $inputs === [] ? null : $this->solver->check([...$exploration->symbols, ...$symbols], SmtBuilder::and($exploration->precondition, $violation, ...$equations))->model;
        $values = [];
        $isTrue = fn (int $index): bool => ($value = $this->models->read((string) $model, self::SYMBOL . $index, SortEnum::Bool)) instanceof ScalarValue && $value->value === true;
        foreach ($model === null ? [] : array_keys($inputs) as $position => $name) {
            $sort = $inputs[$name][0]->sort;
            $value = $this->models->read($model, self::SYMBOL . (3 * $position + 2), $terms[3 * $position + 2]->sort);
            $code = match (true) {
                $isTrue(3 * $position) => 'uninitialized',
                $isTrue(3 * $position + 1) => 'null',
                $value === null => null,
                NullableType::innerOf($sort) instanceof ArrayType => "array of {$value->code()} elements",
                default => $value->code(),
            };
            if ($code !== null) {
                $values[$name] = $code;
            }
        }

        return $values;
    }

    /**
     * Lists the inputs whose values are shown.
     *
     * @param array<string, ExpressionData> $parameters Symbolic parameters.
     * @param HeapData|null $entry Object state at entry.
     * @return array<string, array{ExpressionData, string}> Symbolic value by PHP expression, and the Boolean SMT condition that it is uninitialized; objects are replaced by their properties.
     */
    private function inputs(array $parameters, ?HeapData $entry): array
    {
        $inputs = [];
        foreach ($parameters as $name => $parameter) {
            $type = ObjectType::of($parameter->sort);
            if ($type === null) {
                $inputs["\${$name}"] = [$parameter, SmtBuilder::false()];
                continue;
            }
            $object = $parameter->withoutNull();
            foreach ($entry === null ? [] : $type->model()->properties as $property => $model) {
                if (ObjectType::of($model->type) === null) {
                    $inputs["\${$name}->{$property}"] = [new ExpressionData($model->type, $entry->read($model, $object->term)), SmtBuilder::not($entry->isInitialized($model, $object->term))];
                }
            }
        }

        return $inputs;
    }
}
