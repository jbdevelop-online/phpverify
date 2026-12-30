<?php

declare(strict_types=1);

namespace PHPVerify\Generation;

use PHPVerify\Generation\Data\InputData;
use PHPVerify\Generation\Data\InputSelectionData;
use PHPVerify\Generation\Data\OutcomeCoverageData;
use PHPVerify\Generation\Enum\CoverageEnum;

/**
 * The inputs being selected for one function, up to a limit, and what is known about its outcomes.
 */
final class InputSelection
{
    /** @var array<string, InputData> Inputs by description. */
    private array $inputs = [];

    /** @var list<string> */
    private array $notes = [];

    /** @var array<string, OutcomeCoverageData> What is known about outcomes by description. */
    private array $coverage = [];

    /** @var array<string, string> Boolean SMT conditions that no input meets by description. */
    private array $missed = [];

    /** @var array<string, string> The same for operands that decide conditions. */
    private array $missedDecisions = [];

    /**
     * @param int $limit Most inputs.
     */
    public function __construct(public readonly int $limit) {}

    /**
     * Adds an input unless the same arguments are already present.
     *
     * @param InputData $input Input.
     * @return InputData Input with these arguments among the inputs.
     */
    public function add(InputData $input): InputData
    {
        return $this->inputs[$input->describe()] ??= $input;
    }

    /**
     * Lists the inputs selected so far.
     *
     * @return list<InputData> Distinct inputs in the order they were added.
     */
    public function inputs(): array
    {
        return array_values($this->inputs);
    }

    /**
     * Tells whether the limit is reached, and notes what is not tried for that reason.
     *
     * @param string $further What would be tried next.
     * @return bool True when no further input may be added.
     */
    public function isFull(string $further): bool
    {
        $isFull = count($this->inputs) >= $this->limit;
        if ($isFull) {
            $this->note("Further {$further} were not tried: the limit of {$this->limit} inputs was reached.");
        }

        return $isFull;
    }

    /**
     * Notes what was not found or not attempted.
     *
     * @param string $note Sentence.
     */
    public function note(string $note): void
    {
        $this->notes[] = $note;
    }

    /**
     * Records what is known about an outcome.
     *
     * @param string $outcome Description.
     * @param CoverageEnum $coverage Whether an input has it.
     * @param InputData|null $input The input, or null for none.
     */
    public function record(string $outcome, CoverageEnum $coverage, ?InputData $input = null): void
    {
        $this->coverage[$outcome] = new OutcomeCoverageData($outcome, $coverage, $input);
    }

    /**
     * Tells whether an outcome was sought, whatever the result.
     *
     * @param string $outcome Description.
     * @return bool False when nothing is known about it.
     */
    public function isKnown(string $outcome): bool
    {
        return isset($this->coverage[$outcome]);
    }

    /**
     * Records an outcome that may be possible, but that no input has.
     *
     * @param string $outcome Description.
     * @param string $condition Boolean SMT condition of it.
     * @param bool $isDecision Whether it is about an operand that decides a condition.
     */
    public function missOutcome(string $outcome, string $condition, bool $isDecision): void
    {
        $this->reportMissing($outcome);
        $this->miss($outcome, $condition, $isDecision);
    }

    /**
     * Reports an outcome for which no input was found.
     *
     * @param string $outcome Description.
     */
    public function reportMissing(string $outcome): void
    {
        $this->note("No input found for the {$outcome}.");
        $this->record($outcome, CoverageEnum::Unresolved);
    }

    /**
     * Records a boundary that is possible, but at which there is no input.
     *
     * @param string $boundary Description, which several boundaries may have.
     * @param string $condition Boolean SMT condition of it.
     * @param bool $isDecision Whether it is about an operand that decides a condition.
     */
    public function missBoundary(string $boundary, string $condition, bool $isDecision): void
    {
        $this->miss($boundary . ' (' . (count($this->missed) + count($this->missedDecisions) + 1) . ')', $condition, $isDecision);
    }

    /**
     * Records a condition that no input meets.
     *
     * @param string $description Description.
     * @param string $condition Boolean SMT condition.
     * @param bool $isDecision Whether it is about an operand that decides a condition.
     */
    public function miss(string $description, string $condition, bool $isDecision): void
    {
        if ($isDecision) {
            $this->missedDecisions[$description] = $condition;
        } else {
            $this->missed[$description] = $condition;
        }
    }

    /**
     * Completes the selection.
     *
     * @param list<string> $outcomes Descriptions of all outcomes to seek; those of which nothing is known are unresolved, and what else is known follows them.
     * @return InputSelectionData Selection.
     */
    public function result(array $outcomes): InputSelectionData
    {
        return new InputSelectionData(
            $this->inputs(),
            $this->notes,
            array_map(fn (string $outcome): OutcomeCoverageData => $this->coverage[$outcome] ?? new OutcomeCoverageData($outcome, CoverageEnum::Unresolved), [...$outcomes, ...array_diff(array_keys($this->coverage), $outcomes)]),
            $this->missed,
            $this->missedDecisions,
        );
    }
}
