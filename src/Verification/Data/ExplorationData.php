<?php

declare(strict_types=1);

namespace PHPVerify\Verification\Data;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\HeapData;
use PHPVerify\Analysis\Data\OperationData;
use PHPVerify\Analysis\Enum\ObligationEnum;
use PHPVerify\Analysis\Execution\ProofObligationCollector;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Contract\Data\SignatureData;
use PHPVerify\Verification\AbstractionEnum;

/**
 * The symbolic paths of one function: every execution allowed by the preconditions follows one of them.
 *
 * The converse does not hold. Calls stand for whatever their contracts allow and loops for whatever their
 * invariants allow, and a loop body is explored once, so a path may be infeasible and covering every path covers
 * neither every execution nor every iteration count.
 */
final readonly class ExplorationData
{
    /**
     * @param SignatureData $signature Parameters, `this` included for instance methods.
     * @param array<string, string> $symbols SMT sort by name of every constant the conditions use.
     * @param string $precondition Boolean SMT condition of typed inputs that satisfy the preconditions.
     * @param list<ReturnPathData> $returns Paths that return.
     * @param list<ThrowPathData> $throws Paths that throw.
     * @param ProofObligationCollector $obligations Conditions whose violation leaves the function unverified.
     * @param HeapData|null $entry Object state at entry; null where none is modelled.
     * @param list<AbstractionEnum> $abstractions What approximates the function's behaviour; empty when the paths are exact.
     * @param ExpressionData|null $result Free constant of the return type, which the admitted conditions constrain; null unless requested or when nothing is returned.
     * @param ExpressionData|null $constructed Object a constructor initializes, whose state is that of each path; null for other functions.
     * @param bool $refinable Whether loops had conditions about objects that the analysis did not try to establish.
     * @param list<OperationData> $operations Operations that PHP evaluates as modelled only under a condition, in evaluation order.
     */
    public function __construct(
        public SignatureData $signature,
        public array $symbols,
        public string $precondition,
        public array $returns,
        public array $throws,
        public ProofObligationCollector $obligations,
        public ?HeapData $entry,
        public array $abstractions,
        public ?ExpressionData $result = null,
        public ?ExpressionData $constructed = null,
        public bool $refinable = false,
        public array $operations = [],
    ) {}

    /**
     * Builds the condition that some return or exception leaving the function violates the conditions the contract imposes there.
     *
     * Where these may be undefined, the obligation of contract well-definedness is violated instead.
     *
     * @return string Boolean SMT disjunction of the violating paths.
     */
    public function violation(): string
    {
        return SmtBuilder::or(...array_map(
            static fn (ReturnPathData|ThrowPathData $exit): string => SmtBuilder::and($exit->point->path, SmtBuilder::not($exit->ensured->term)),
            [...$this->returns, ...$this->throws],
        ));
    }

    /**
     * Lists the parts of the contract an execution may violate.
     *
     * Together with exact paths and {@see modelled()} inputs, a violation is a fact about the function.
     *
     * @return array<string, string> Boolean SMT condition by description; parts that cannot be violated are left out.
     */
    public function contractViolations(): array
    {
        $violations = ['postcondition' => $this->violation()];
        foreach ([ObligationEnum::ClassInvariant, ObligationEnum::ClassTransition] as $obligation) {
            $violations[$obligation->description()] = SmtBuilder::or(...$this->obligations->conditions($obligation));
        }

        return array_filter($violations, static fn (string $violation): bool => $violation !== SmtBuilder::false());
    }

    /**
     * States for which inputs the contract is undefined, as where it divides by zero.
     *
     * While such an input is possible the contract itself is in question, so no violation of it is concluded.
     *
     * @return string Boolean SMT condition; false when the contract is defined for all inputs.
     */
    public function undefinedContract(): string
    {
        $undefined = SmtBuilder::or(...$this->obligations->conditions(ObligationEnum::ContractDefinedness));

        return $undefined === SmtBuilder::false() ? $undefined : SmtBuilder::and($this->precondition, $undefined);
    }

    /**
     * Restricts the paths to executions that PHP performs as modelled.
     *
     * Where an operation may overflow, for example, the model goes on with a value PHP does not compute.
     *
     * @return self Same paths, for inputs that violate at most what is stated about the resulting objects.
     */
    public function modelled(): self
    {
        $violations = [];
        foreach (ObligationEnum::cases() as $obligation) {
            if (!$obligation->statesResult()) {
                array_push($violations, ...$this->obligations->conditions($obligation));
            }
        }

        return $this->restricted(SmtBuilder::not(SmtBuilder::or(...$violations)));
    }

    /**
     * Restricts the paths to inputs that satisfy a further condition.
     *
     * @param string $condition Boolean SMT condition.
     * @param array<string, string> $symbols SMT sort by name of the constants only the condition uses.
     * @return self Same paths.
     */
    public function restricted(string $condition, array $symbols = []): self
    {
        return new self(
            $this->signature,
            [...$this->symbols, ...$symbols],
            SmtBuilder::and($this->precondition, $condition),
            $this->returns,
            $this->throws,
            $this->obligations,
            $this->entry,
            $this->abstractions,
            $this->result,
            $this->constructed,
            $this->refinable,
            $this->operations,
        );
    }
}
