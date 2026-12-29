<?php

declare(strict_types=1);

namespace PHPVerify;

/**
 * Result of verifying one annotated declaration.
 */
final readonly class VerificationResult
{
    /**
     * @param string $name Qualified name of a function, or name of a method.
     * @param int $line Line the declaration starts at.
     * @param VerificationStatus $status Outcome.
     * @param string $message Human-readable explanation.
     * @param string|null $counterexample Solver model, when available.
     * @param string|null $class Qualified name of the class declaring a method; null for functions and anonymous classes.
     * @param int|null $causeLine Line of the statement or operation the outcome is about, when one is known.
     * @param array<string, string> $inputs Inputs of the counterexample: PHP code of the value by expression, such as `$this->size`.
     * @param CounterexampleKind|null $kind Whether running the code certainly reaches the counterexample; null without one.
     * @param list<string> $assumedUndeclared Namespaced functions that the outcome assumes no code outside the analysed source declares, since an unqualified call would invoke them.
     * @param array<int, list<string>> $obstacles Unsupported constructs besides the one the message names, by line, when the analysis stopped at one.
     */
    public function __construct(
        public string $name,
        public int $line,
        public VerificationStatus $status,
        public string $message,
        public ?string $counterexample = null,
        public ?string $class = null,
        public ?int $causeLine = null,
        public array $inputs = [],
        public ?CounterexampleKind $kind = null,
        public array $assumedUndeclared = [],
        public array $obstacles = [],
    ) {}

    /**
     * Returns the result with a counterexample.
     *
     * @param string|null $model Counterexample as the solver or the search for it states it.
     * @param array<string, string> $inputs PHP code of the inputs by expression.
     * @param CounterexampleKind $kind Whether the inputs certainly lead to the failure.
     * @return self Same result with the counterexample.
     */
    public function withCounterexample(?string $model, array $inputs, CounterexampleKind $kind): self
    {
        return new self($this->name, $this->line, $this->status, $this->message, $model, $this->class, $this->causeLine, $inputs, $kind, $this->assumedUndeclared, $this->obstacles);
    }

    /**
     * Returns the result naming the class that declares the method.
     *
     * @param string|null $class Qualified class name, or null when there is none.
     * @return self Same result with the class.
     */
    public function inClass(?string $class): self
    {
        return new self($this->name, $this->line, $this->status, $this->message, $this->counterexample, $class, $this->causeLine, $this->inputs, $this->kind, $this->assumedUndeclared, $this->obstacles);
    }

    /**
     * Returns the result naming the functions it assumes to be undeclared.
     *
     * @param list<string> $functions Fully qualified function names.
     * @return self Same result with these functions.
     */
    public function assuming(array $functions): self
    {
        return new self($this->name, $this->line, $this->status, $this->message, $this->counterexample, $this->class, $this->causeLine, $this->inputs, $this->kind, $functions, $this->obstacles);
    }

    /**
     * Returns the result naming the other constructs that are not supported.
     *
     * @param array<int, list<string>> $obstacles Constructs by line.
     * @return self Same result with these constructs.
     */
    public function besides(array $obstacles): self
    {
        return new self($this->name, $this->line, $this->status, $this->message, $this->counterexample, $this->class, $this->causeLine, $this->inputs, $this->kind, $this->assumedUndeclared, $obstacles);
    }

    /**
     * Returns the full name of the declaration.
     *
     * @return string Function name, or `Class::method`.
     */
    public function declaration(): string
    {
        return $this->class === null ? $this->name : $this->class . '::' . $this->name;
    }
}
