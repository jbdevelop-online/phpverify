<?php

declare(strict_types=1);

namespace PHPVerify\Solver;

/**
 * Solver that remembers the answers of another one, since the analysis of related declarations and paths repeats queries.
 *
 * An answer depends on nothing but the constants and the formula. A failure is not an answer, so the query is asked again.
 */
final class MemoizingSolver implements Solver
{
    /** @var array<string, SolverResult> Answers by query, the most recently used last. */
    private array $answers = [];

    /**
     * @param Solver $solver Answers the queries.
     * @param int $capacity Most answers to remember.
     */
    public function __construct(private readonly Solver $solver, private readonly int $capacity = 20_000) {}

    /** @inheritDoc */
    public function check(array $variables, string $formula): SolverResult
    {
        $key = hash('sha256', serialize($variables) . $formula, true);
        $result = $this->answers[$key] ?? $this->solver->check($variables, $formula);
        unset($this->answers[$key]);
        if (!$result->failed) {
            $this->answers[$key] = $result;
        }
        if (count($this->answers) > $this->capacity) {
            unset($this->answers[array_key_first($this->answers)]);
        }

        return $result;
    }
}
