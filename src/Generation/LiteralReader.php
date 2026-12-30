<?php

declare(strict_types=1);

namespace PHPVerify\Generation;

use PhpParser\Node;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Type\ClassConstantsInterface;
use PHPVerify\Analysis\Type\EnumModelsInterface;
use PHPVerify\Contract\ClassRegistry;
use PHPVerify\Contract\ContractReader;
use PHPVerify\Contract\Data\ContractExpressionData;
use PHPVerify\Contract\Data\ThrowsClauseData;
use PHPVerify\Generation\Data\LiteralsData;
use PHPVerify\Generation\Policy\GenerationLimitsPolicy;

/**
 * Collects the literals of a function's contracts and body, the values of the class constants they read, and the backing values of enums it converts values to.
 */
final readonly class LiteralReader
{
    /**
     * @param ContractReader $contracts Reads and parses contract expressions.
     * @param GenerationLimitsPolicy $limits Most literals per type.
     */
    public function __construct(private ContractReader $contracts, private GenerationLimitsPolicy $limits) {}

    /**
     * Reads the literals of a function.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Annotated function declaration.
     * @param ClassRegistry|null $classes Classes of the source, whose constants and enums the function may use, or null.
     * @return LiteralsData Distinct literals, those of the contracts first.
     */
    public function read(Stmt\Function_|Stmt\ClassMethod $function, ?ClassRegistry $classes = null): LiteralsData
    {
        $contracts = $this->contracts->read($function);
        $expressions = [...$contracts->requires, ...$contracts->ensures, ...array_map(static fn (ThrowsClauseData $clause): ContractExpressionData => $clause->ensures, $contracts->throws)];
        $nodes = [...array_map($this->contracts->parse(...), $expressions), ...$function->stmts ?? []];
        $finder = new NodeFinder();
        $nodes = [...$nodes, ...$classes === null ? [] : $this->constantValues($finder->findInstanceOf($nodes, Node\Expr\ClassConstFetch::class), $classes->constants())];
        $negated = array_map(static fn (Node\Expr\UnaryMinus $minus): int|float|null => $minus->expr instanceof Scalar\Int_ || $minus->expr instanceof Scalar\Float_ ? -$minus->expr->value : null, $finder->findInstanceOf($nodes, Node\Expr\UnaryMinus::class));
        $integers = array_map(static fn (Scalar\Int_ $integer): int => $integer->value, $finder->findInstanceOf($nodes, Scalar\Int_::class));
        $floats = array_map(static fn (Scalar\Float_ $float): float => $float->value, $finder->findInstanceOf($nodes, Scalar\Float_::class));
        $strings = array_map(static fn (Scalar\String_ $string): string => $string->value, $finder->findInstanceOf($nodes, Scalar\String_::class));
        $backing = $classes === null ? [] : $this->backingValues($finder->findInstanceOf($nodes, Node\Expr\StaticCall::class), $function, $classes->enums());

        return new LiteralsData(
            array_slice(array_values(array_unique([...$integers, ...array_filter([...$negated, ...$backing], is_int(...))])), 0, $this->limits->maxLiterals()),
            array_slice(array_values(array_unique([...$strings, ...array_filter($backing, is_string(...))])), 0, $this->limits->maxLiterals()),
            array_slice(array_values(array_unique([...$floats, ...array_filter($negated, is_float(...))])), 0, $this->limits->maxLiterals()),
        );
    }

    /**
     * Lists the values of the class constants a function reads.
     *
     * @param list<Node\Expr\ClassConstFetch> $fetches Class constant nodes.
     * @param ClassConstantsInterface $constants Class constants of the source.
     * @return list<Node\Expr> Values that are certain; enum cases are left out.
     */
    private function constantValues(array $fetches, ClassConstantsInterface $constants): array
    {
        $values = [];
        foreach ($fetches as $fetch) {
            $class = $fetch->class instanceof Node\Name ? $constants->denoted($fetch->class, null) : null;
            try {
                $values[] = $class === null || !$fetch->name instanceof Node\Identifier ? null : $constants->value($class, $fetch->name->toString(), null, false);
            } catch (UnsupportedException) {
                continue;
            }
        }

        return array_values(array_filter($values));
    }

    /**
     * Lists the backing values of the enums whose static methods are called.
     *
     * @param list<Node\Expr\StaticCall> $calls Static calls of the function.
     * @param Stmt\Function_|Stmt\ClassMethod $function Function, whose enum `self` denotes.
     * @param EnumModelsInterface $enums Enums of the source.
     * @return list<int|string> Backing values.
     */
    private function backingValues(array $calls, Stmt\Function_|Stmt\ClassMethod $function, EnumModelsInterface $enums): array
    {
        $values = [];
        foreach ($calls as $call) {
            try {
                $enum = match (true) {
                    !$call->class instanceof Node\Name => null,
                    in_array($call->class->toLowerString(), ['self', 'static'], true) => $function instanceof Stmt\ClassMethod ? $enums->declaring($function) : null,
                    default => $enums->find($call->class->toLowerString()),
                };
            } catch (UnsupportedException) {
                $enum = null;
            }
            array_push($values, ...array_filter(array_values($enum?->model->cases ?? []), static fn (int|string|null $value): bool => $value !== null));
        }

        return $values;
    }
}
