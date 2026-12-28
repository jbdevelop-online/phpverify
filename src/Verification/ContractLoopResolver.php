<?php

declare(strict_types=1);

namespace PHPVerify\Verification;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\SymbolicStateData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Heap\LoopHeapEffects;
use PHPVerify\Analysis\Heap\PropertyWriteScanner;
use PHPVerify\Analysis\Loop\LoopContractResolverInterface;
use PHPVerify\Analysis\Loop\LoopObjectResolverInterface;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\NullableType;
use PHPVerify\Analysis\Type\ObjectType;
use PHPVerify\Analysis\Type\TypeInterface;
use PHPVerify\Contract\Data\LoopContractsData;
use PHPVerify\Contract\LoopContractReader;
use PHPVerify\Contract\Policy\SymbolNamingPolicy;

/**
 * Compiles the loop annotations of one function body with the contract compiler, relates the class invariants of objects
 * at a loop head to those where the loop is entered, and names the constants of loop iterations.
 */
final class ContractLoopResolver implements LoopContractResolverInterface, LoopObjectResolverInterface
{
    /** @var array<string, string> */
    private array $symbols = [];

    /** @var array<int, LoopContractsData> */
    private array $contracts = [];

    private bool $inductive = false;

    private bool $offered = false;

    /**
     * @param LoopContractReader $reader Reader of loop annotations.
     * @param SymbolNamingPolicy $naming Owner of solver constant names.
     * @param \Closure(list<string>, array<string, ExpressionData>): ExpressionData $clauses Compiles the conjunction of contract expressions in a scope.
     * @param \Closure(string, array<string, ExpressionData>): ExpressionData $expression Compiles one contract expression in a scope.
     * @param InvariantChecker|null $objects Class invariants of objects; null guarantees nothing about them.
     * @param PropertyWriteScanner $writes Scanner recognising property writes.
     * @param LoopHeapEffects $effects Decides which loops may change object state.
     */
    public function __construct(
        private readonly LoopContractReader $reader,
        private readonly SymbolNamingPolicy $naming,
        private readonly \Closure $clauses,
        private readonly \Closure $expression,
        private readonly ?InvariantChecker $objects = null,
        private readonly PropertyWriteScanner $writes = new PropertyWriteScanner(),
        private readonly LoopHeapEffects $effects = new LoopHeapEffects(),
    ) {}

    /** @inheritDoc */
    public function invariant(Stmt $loop, array $variables): ExpressionData
    {
        return ($this->clauses)($this->contractsOf($loop)->invariants, $variables);
    }

    /** @inheritDoc */
    public function hasVariant(Stmt $loop): bool
    {
        return $this->contractsOf($loop)->variant !== null;
    }

    /** @inheritDoc */
    public function variant(Stmt $loop, array $variables): ExpressionData
    {
        $variant = $this->contractsOf($loop)->variant ?? throw new \LogicException('The loop declares no measure.');

        return ($this->expression)($variant, $variables)->requireSort(SortEnum::Int);
    }

    /** @inheritDoc */
    public function fresh(string $variable, TypeInterface $sort): string
    {
        $symbol = $this->naming->loopSymbol(count($this->symbols) + 1, $variable);
        $this->symbols[$symbol] = $sort->smtSort();

        return $symbol;
    }

    /**
     * An object of a trusted class that satisfied its class invariants where the loop is entered satisfies them at every
     * head: only a method running on an object writes the properties its invariants read, and calls end with them
     * established. `$this` is excepted where the loop itself writes such a property.
     *
     * @inheritDoc
     */
    public function preserved(Stmt $loop, SymbolicStateData $entry, SymbolicStateData $head, array $modified): string
    {
        if ($this->objects === null || $entry->heap === null || $head->heap === null) {
            return SmtBuilder::true();
        }

        $facts = [];
        $receiver = $head->variables['this'] ?? null;
        $broken = $receiver !== null && $this->writesConstrained($loop, $receiver) ? $receiver : null;
        foreach (array_diff_key($head->variables, $modified) as $value) {
            if (!$this->objects->guarantees($value)) {
                continue;
            }
            $reference = $value->sort instanceof NullableType ? SmtBuilder::nonNull($value->term) : $value->term;
            $excepted = $broken !== null && ObjectType::of($value->sort)?->equals($broken->sort) === true
                ? SmtBuilder::apply('=', $reference, $broken->term)
                : SmtBuilder::false();
            $facts[] = SmtBuilder::or($excepted, SmtBuilder::implies($this->objects->holds($value, $entry->heap, $head->path), $this->objects->holds($value, $head->heap, $head->path)));
        }

        return SmtBuilder::and(...$facts);
    }

    /**
     * The candidates are the class invariants of objects held by modified variables and, where the loop itself writes
     * a property they constrain, those of `$this`; and the transitions of `$this` since entry, where the loop may change
     * object state.
     *
     * @inheritDoc
     */
    public function candidates(Stmt $loop, SymbolicStateData $state, array $modified): string
    {
        $objects = $this->objects;
        if ($objects === null || $state->heap === null) {
            return SmtBuilder::true();
        }

        $held = array_filter(array_intersect_key($state->variables, $modified), $objects->applies(...));
        $receiver = $state->variables['this'] ?? null;
        $receiver = $receiver !== null && !$objects->constructs($receiver) ? $receiver : null;
        if ($receiver !== null && $objects->applies($receiver) && $this->writesConstrained($loop, $receiver)) {
            $held['this'] = $receiver;
        }
        $changes = $receiver !== null && $objects->restricts($receiver) && $this->effects->changes($loop);
        $this->offered = $this->offered || $held !== [] || $changes;
        if (!$this->inductive) {
            return SmtBuilder::true();
        }

        return SmtBuilder::and(
            ...array_values(array_map(static fn (ExpressionData $value): string => $objects->holds($value, $state->heap, $state->path), $held)),
            ...($changes ? array_values($objects->transitions($receiver, $state->heap, $state->path)) : []),
        );
    }

    /**
     * Returns a resolver that supplies candidate conditions about objects, which every loop must then establish.
     *
     * @return self Resolver for one further analysis of the same function.
     */
    public function withCandidates(): self
    {
        $resolver = clone $this;
        $resolver->inductive = true;

        return $resolver;
    }

    /**
     * Tells whether some loop had candidate conditions about objects, whether or not they were supplied.
     *
     * @return bool True when supplying them may verify more.
     */
    public function offersCandidates(): bool
    {
        return $this->offered;
    }

    /**
     * Tells whether a loop may itself write a property that the class of `$this` constrains.
     *
     * @param Stmt $loop Loop statement.
     * @param ExpressionData $receiver Value of `$this`.
     * @return bool True when the loop writes properties and names a constrained one, or computes a property name.
     */
    private function writesConstrained(Stmt $loop, ExpressionData $receiver): bool
    {
        $class = ObjectType::of($receiver->sort)?->model();

        return $class !== null && $this->writes->writesIn([$loop]) && (new NodeFinder())->findFirst([$loop], static fn (Node $node): bool => $node instanceof Expr\PropertyFetch
            && (!$node->name instanceof Node\Identifier || $class->constrains($node->name->toString()))) !== null;
    }

    /**
     * Returns the solver constants introduced for loop iterations so far.
     *
     * @return array<string, string> Constant name mapped to its SMT sort.
     */
    public function symbols(): array
    {
        return $this->symbols;
    }

    /**
     * Tells whether some loop has been abstracted by its annotations.
     *
     * @return bool True once the annotations of a loop have been read.
     */
    public function hasAbstracted(): bool
    {
        return $this->contracts !== [];
    }

    /**
     * Reads a loop's annotations once.
     *
     * @param Stmt $loop Loop statement.
     * @return LoopContractsData Annotations of the loop.
     */
    private function contractsOf(Stmt $loop): LoopContractsData
    {
        return $this->contracts[spl_object_id($loop)] ??= $this->reader->read($loop);
    }
}
