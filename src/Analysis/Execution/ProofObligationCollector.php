<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\ObligationEnum;
use PHPVerify\Analysis\Exception\UndefinedVariableException;
use PHPVerify\Analysis\Smt\SmtBuilder;

/**
 * Collects path conditions that must be unsatisfiable for a function to be verifiable.
 */
final class ProofObligationCollector
{
    /** @var array<string, list<string>> */
    private array $conditions = [];

    /** @var array<string, array<string, list<string>>> */
    private array $subjects = [];

    /** @var array<string, array<int, list<string>>> */
    private array $lines = [];

    private ?int $line = null;

    /**
     * @param SymbolicSizeBudget $size Budget charged for every recorded condition.
     */
    public function __construct(private readonly SymbolicSizeBudget $size = new SymbolicSizeBudget()) {}

    /**
     * Records a path condition that violates the given property.
     *
     * @param ObligationEnum $obligation Violated property.
     * @param string $path SMT path condition reaching the violation.
     * @param string|null $subject What the condition concerns, to name it when it is violated.
     */
    public function add(ObligationEnum $obligation, string $path, ?string $subject = null): void
    {
        $this->size->reserve($path);
        $this->record($obligation, $path);
        if ($subject !== null) {
            $this->subjects[$obligation->name][$subject][] = $path;
        }
    }

    /**
     * Records the paths on which the expression's safety condition may fail as violations of a property.
     *
     * @param ObligationEnum $obligation Property the safety condition establishes.
     * @param string $path SMT path condition on which the expression is evaluated.
     * @param ExpressionData $expression Compiled expression with its safety condition.
     */
    public function requireSafe(ObligationEnum $obligation, string $path, ExpressionData $expression): void
    {
        if (!$expression->isSafe()) {
            $this->addViolation($obligation, $path, $expression->safe);
        }
    }

    /**
     * Records that the expression may be unsafe on the path and returns the path assuming it is safe.
     *
     * @param string $path SMT path condition before evaluating the expression.
     * @param ExpressionData $expression Compiled expression with its safety condition.
     * @return string Path condition strengthened with the expression's safety.
     */
    public function assumeSafe(string $path, ExpressionData $expression): string
    {
        return $this->assumeEstablished(ObligationEnum::IntegerSafety, $path, $expression->safe);
    }

    /**
     * Records that the condition may fail on the path and returns the path assuming it holds.
     *
     * @param ObligationEnum $obligation Property the condition establishes.
     * @param string $path SMT path condition on which the condition is required.
     * @param string $condition Boolean SMT condition.
     * @return string Path condition strengthened with the condition.
     */
    public function assumeEstablished(ObligationEnum $obligation, string $path, string $condition): string
    {
        if ($condition === SmtBuilder::true()) {
            return $path;
        }

        $this->addViolation($obligation, $path, $condition);

        return SmtBuilder::and($path, $condition);
    }

    /**
     * Records that the condition may fail on the path.
     *
     * @param ObligationEnum $obligation Property the condition establishes.
     * @param string $path SMT path condition on which the condition is required.
     * @param string $condition Boolean SMT condition.
     */
    public function addViolation(ObligationEnum $obligation, string $path, string $condition): void
    {
        $this->size->reserve($path, $condition);
        $this->record($obligation, SmtBuilder::and($path, SmtBuilder::not($condition)));
    }

    /**
     * Names the line of the statement that the following conditions belong to.
     *
     * @param int|null $line Line, or null outside statements.
     * @return int|null Line named before.
     */
    public function at(?int $line): ?int
    {
        [$outer, $this->line] = [$this->line, $line];

        return $outer;
    }

    /**
     * Returns what is recorded, so that an exploration to be repeated can be dropped.
     *
     * @return array{array<string, list<string>>, array<string, array<string, list<string>>>, array<string, array<int, list<string>>>} Records for restore().
     */
    public function recorded(): array
    {
        return [$this->conditions, $this->subjects, $this->lines];
    }

    /**
     * Drops everything recorded since.
     *
     * @param array{array<string, list<string>>, array<string, array<string, list<string>>>, array<string, array<int, list<string>>>} $recorded Records returned by recorded().
     */
    public function restore(array $recorded): void
    {
        [$this->conditions, $this->subjects, $this->lines] = $recorded;
    }

    /**
     * Stores a violating path condition with the current line.
     *
     * @param ObligationEnum $obligation Violated property.
     * @param string $condition SMT path condition.
     */
    private function record(ObligationEnum $obligation, string $condition): void
    {
        $this->conditions[$obligation->name][] = $condition;
        if ($this->line !== null) {
            $this->lines[$obligation->name][$this->line][] = $condition;
        }
    }

    /**
     * Runs a compilation, turning a read of an undefined variable into an initialization obligation on the path.
     *
     * @param string $path SMT path condition reaching the compiled expression.
     * @param \Closure(): ExpressionData $compilation Compilation to run.
     * @return ExpressionData|null Compiled expression, or null when an undefined variable is read.
     */
    public function initialized(string $path, \Closure $compilation): ?ExpressionData
    {
        try {
            return $compilation();
        } catch (UndefinedVariableException) {
            $this->add(ObligationEnum::VariableInitialization, $path);

            return null;
        }
    }

    /**
     * Lists the recorded violating path conditions of a property.
     *
     * @param ObligationEnum $obligation Property to look up.
     * @return list<string> SMT path conditions; empty when none were recorded.
     */
    public function conditions(ObligationEnum $obligation): array
    {
        return $this->conditions[$obligation->name] ?? [];
    }

    /**
     * Groups the violating path conditions of a property by the subject they were recorded with.
     *
     * @param ObligationEnum $obligation Property to look up.
     * @return array<string, list<string>> SMT path conditions by subject; conditions without one are left out.
     */
    public function subjects(ObligationEnum $obligation): array
    {
        return $this->subjects[$obligation->name] ?? [];
    }

    /**
     * Groups the violating path conditions of a property by the line of the statement they belong to.
     *
     * @param ObligationEnum $obligation Property to look up.
     * @return array<int, list<string>> SMT path conditions by line; conditions about the function as a whole are left out.
     */
    public function lines(ObligationEnum $obligation): array
    {
        return $this->lines[$obligation->name] ?? [];
    }
}
