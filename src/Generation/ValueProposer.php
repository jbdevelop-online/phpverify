<?php

declare(strict_types=1);

namespace PHPVerify\Generation;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Smt\PhpArraySmt;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\AbstractIntStringType;
use PHPVerify\Analysis\Type\ArrayType;
use PHPVerify\Analysis\Type\ByteStringType;
use PHPVerify\Analysis\Type\EnumType;
use PHPVerify\Analysis\Type\FloatType;
use PHPVerify\Analysis\Type\NullableType;
use PHPVerify\Analysis\Type\NullType;
use PHPVerify\Analysis\Type\UnionType;
use PHPVerify\Analysis\Value\ModelReader;
use PHPVerify\Analysis\Value\ScalarValue;
use PHPVerify\Analysis\Value\ValueInterface;
use PHPVerify\Generation\Exception\GenerationLimitException;
use PHPVerify\Generation\Exception\UndecidedException;
use PHPVerify\Generation\Exception\UnestablishedException;
use PHPVerify\Generation\Policy\GenerationLimitsPolicy;
use PHPVerify\Generation\Value\ArrayValue;
use PHPVerify\Solver\SolverStatus;

/**
 * Proposes a value that a term may have under a condition, as a solver's model gives it.
 */
class ValueProposer
{
    private const string SYMBOL = 'g!value';

    /**
     * @param GenerationSolver $solver Decides which values are possible.
     * @param GenerationLimitsPolicy $limits Most elements of arrays.
     * @param ModelReader $models Reads the values of models.
     */
    public function __construct(
        protected readonly GenerationSolver $solver,
        private readonly GenerationLimitsPolicy $limits = new GenerationLimitsPolicy(),
        private readonly ModelReader $models = new ModelReader(),
    ) {}

    /**
     * Finds a possible value.
     *
     * @param array<string, string> $symbols SMT sort by constant name.
     * @param string $condition Boolean SMT condition.
     * @param ExpressionData $term Term.
     * @return ValueInterface Value of some model, or parts of several ones when the term has more than one value.
     * @throws UnestablishedException When none was found or the type is unsupported.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    public function propose(array $symbols, string $condition, ExpressionData $term): ValueInterface
    {
        $type = $term->sort;

        return match (true) {
            $type instanceof NullableType => $this->isPossible($symbols, SmtBuilder::and($condition, $type->nullness($term->term)))
                ? new ScalarValue(null)
                : $this->propose($symbols, $condition, $type->withoutNull($term)),
            $type instanceof UnionType => $this->proposeMember($symbols, $condition, $term, $type),
            $type instanceof ArrayType => $this->proposeArray($symbols, $condition, $term, $type),
            $type instanceof AbstractIntStringType => $this->proposeIntString($symbols, $condition, $type->alternatives($term), PhpArraySmt::isIntKey($term->term)),
            $type->equals(SortEnum::Int) => $this->integer($symbols, $condition, $term),
            $type->equals(new ByteStringType()) => $this->string($symbols, $condition, $term),
            $type->equals(SortEnum::Bool) => new ScalarValue(match (true) {
                $this->isPossible($symbols, SmtBuilder::and($condition, $term->term)) => true,
                $this->isPossible($symbols, SmtBuilder::and($condition, SmtBuilder::not($term->term))) => false,
                default => throw new UnestablishedException('there is no value'),
            }),
            $type instanceof FloatType, $type instanceof EnumType => $this->read($symbols, $condition, $term),
            default => throw new UnestablishedException("results of type {$type->name()} are not compared"),
        };
    }

    /**
     * Finds a possible value of a term that may be of several types.
     *
     * @param array<string, string> $symbols SMT sort by constant name.
     * @param string $condition Boolean SMT condition.
     * @param ExpressionData $term Term.
     * @param UnionType $type Its type.
     * @return ValueInterface Value of the first possible type.
     * @throws UnestablishedException When none was found.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    private function proposeMember(array $symbols, string $condition, ExpressionData $term, UnionType $type): ValueInterface
    {
        foreach ($type->members as $member) {
            $isMember = SmtBuilder::and($condition, UnionType::isMember($member, $term->term));
            if ($this->isPossible($symbols, $isMember)) {
                return $member instanceof NullType ? new ScalarValue(null) : $this->propose($symbols, $isMember, $type->member($term, $member));
            }
        }

        throw new UnestablishedException('there is no value');
    }

    /**
     * Finds a possible array.
     *
     * @param array<string, string> $symbols SMT sort by constant name.
     * @param string $condition Boolean SMT condition.
     * @param ExpressionData $term Array.
     * @param ArrayType $type Its type.
     * @return ArrayValue Array.
     * @throws UnestablishedException When none was found or it is too large.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    private function proposeArray(array $symbols, string $condition, ExpressionData $term, ArrayType $type): ArrayValue
    {
        $size = $this->integer($symbols, $condition, new ExpressionData(SortEnum::Int, PhpArraySmt::count($term->term)));
        $count = is_int($size->value) ? $size->value : throw new \LogicException('Not a count.');
        if ($count > $this->limits->maxElements()) {
            throw new UnestablishedException("arrays of more than {$this->limits->maxElements()} elements are not compared");
        }
        $condition = SmtBuilder::and($condition, $size->equals(new ExpressionData(SortEnum::Int, PhpArraySmt::count($term->term))));
        $elements = [];
        for ($position = 0; $position < $count; ++$position) {
            $key = PhpArraySmt::keyAt($term->term, (string) $position);
            $name = $this->proposeIntString($symbols, $condition, [
                new ExpressionData(SortEnum::Int, "(key_int {$key})"),
                new ExpressionData(new ByteStringType(), "(key_str {$key})"),
            ], PhpArraySmt::isIntKey($key))->value;
            $named = SmtBuilder::and($condition, SmtBuilder::apply('=', $key, ArrayValue::key(is_int($name) || is_string($name) ? $name : throw new \LogicException('Not a key.'))));
            $element = new ExpressionData($type->value, PhpArraySmt::valueAt($term->term, (string) $position));
            $elements[$name] = $this->propose($symbols, $named, $element);
            $condition = SmtBuilder::and($named, $elements[$name]->equals($element));
        }

        return new ArrayValue($elements);
    }

    /**
     * Proposes an integer.
     *
     * @param array<string, string> $symbols SMT sort by constant.
     * @param string $condition Boolean SMT condition.
     * @param ExpressionData $term Integer term.
     * @return ScalarValue Value.
     * @throws UnestablishedException When there is none or it is not decided.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    protected function integer(array $symbols, string $condition, ExpressionData $term): ScalarValue
    {
        return $this->scalar($symbols, $condition, $term);
    }

    /**
     * Proposes a string.
     *
     * @param array<string, string> $symbols SMT sort by constant.
     * @param string $condition Boolean SMT condition.
     * @param ExpressionData $term String term.
     * @return ScalarValue Value.
     * @throws UnestablishedException When there is none or it is not decided.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    protected function string(array $symbols, string $condition, ExpressionData $term): ScalarValue
    {
        return $this->scalar($symbols, $condition, $term);
    }

    /**
     * Reads a scalar from a model.
     *
     * @param array<string, string> $symbols SMT sort by constant.
     * @param string $condition Boolean SMT condition.
     * @param ExpressionData $term Integer or string term.
     * @return ScalarValue Value.
     * @throws UnestablishedException When there is none or it is not decided.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    protected function scalar(array $symbols, string $condition, ExpressionData $term): ScalarValue
    {
        $value = $this->read($symbols, $condition, $term);

        return $value instanceof ScalarValue ? $value : throw new \LogicException('Not a scalar.');
    }

    /**
     * Proposes the value of a term that is an integer or a string.
     *
     * @param array<string, string> $symbols SMT sort by constant.
     * @param string $condition Boolean SMT condition.
     * @param array{ExpressionData, ExpressionData} $alternatives Integer and string it holds.
     * @param string $isInteger Boolean SMT condition that it holds the integer.
     * @return ScalarValue Value.
     * @throws UnestablishedException When there is none or it is not decided.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    private function proposeIntString(array $symbols, string $condition, array $alternatives, string $isInteger): ScalarValue
    {
        $integer = SmtBuilder::and($condition, $isInteger);

        return $this->isPossible($symbols, $integer)
            ? $this->integer($symbols, $integer, $alternatives[0])
            : $this->string($symbols, SmtBuilder::and($condition, SmtBuilder::not($isInteger)), $alternatives[1]);
    }

    /**
     * Reads the value of a term from a model.
     *
     * @param array<string, string> $symbols SMT sort by constant.
     * @param string $condition Boolean SMT condition.
     * @param ExpressionData $term Term of a type whose values models write.
     * @return ValueInterface Value.
     * @throws UnestablishedException When there is none or it is not decided.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    private function read(array $symbols, string $condition, ExpressionData $term): ValueInterface
    {
        return $this->values($symbols, $condition, [$term])[0] ?? throw new UndecidedException('the solver gave no readable value');
    }

    /**
     * Reads the values terms have in one model.
     *
     * @param array<string, string> $symbols SMT sort by constant name.
     * @param string $condition Boolean SMT condition.
     * @param list<ExpressionData> $terms Terms one literal denotes the values of.
     * @return list<ValueInterface|null> Value of each term, or null where it is not readable.
     * @throws UnestablishedException When the condition is impossible, which leaves nothing open.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    private function values(array $symbols, string $condition, array $terms): array
    {
        $equations = [];
        foreach ($terms as $index => $term) {
            $symbols[self::SYMBOL . $index] = $term->sort->smtSort();
            $equations[] = SmtBuilder::apply('=', self::SYMBOL . $index, $term->term);
        }
        $result = $this->solver->check($symbols, SmtBuilder::and($condition, ...$equations));
        if ($result->status === SolverStatus::Unsatisfiable) {
            throw new UnestablishedException('there is no value');
        }
        if ($result->model === null) {
            $this->solver->leaveOpen();
        }

        return array_map(
            fn (int $index): ?ValueInterface => $result->status === SolverStatus::Satisfiable ? $this->models->read((string) $result->model, self::SYMBOL . $index, $terms[$index]->sort) : null,
            array_keys($terms),
        );
    }

    /**
     * Decides whether a condition is possible.
     *
     * @param array<string, string> $symbols SMT sort by constant name.
     * @param string $condition Boolean SMT condition.
     * @return bool True when it is satisfiable.
     * @throws UndecidedException When the solver is undecided.
     * @throws GenerationLimitException When a limit is exceeded.
     */
    public function isPossible(array $symbols, string $condition): bool
    {
        return $condition !== SmtBuilder::false() && match ($this->solver->check($symbols, $condition)->status) {
            SolverStatus::Satisfiable => true,
            SolverStatus::Unsatisfiable => false,
            SolverStatus::Unknown => throw new UndecidedException('the solver did not decide the outcome'),
        };
    }
}
