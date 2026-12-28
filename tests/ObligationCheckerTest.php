<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPVerify\Analysis\Enum\ObligationEnum;
use PHPVerify\Analysis\Execution\ProofObligationCollector;
use PHPVerify\Analysis\Execution\SymbolicSizeBudget;
use PHPVerify\Solver\Solver;
use PHPVerify\Solver\SolverResult;
use PHPVerify\Solver\SolverStatus;
use PHPVerify\Verification\ObligationChecker;

/**
 * How a violated obligation names its subject, and how many queries that takes.
 */
final class ObligationCheckerTest extends TestCase
{
    /**
     * @param list<string> $violated Reachable conditions.
     */
    #[DataProvider('violations')]
    public function testNamesTheFirstViolatedSubjectWithBoundedQueries(int $subjects, array $violated, ?string $undecided, ?string $expected, int $queries): void
    {
        $solver = $this->solver($violated, $undecided);
        $obligations = new ProofObligationCollector(new SymbolicSizeBudget());
        foreach (range(1, $subjects) as $number) {
            $obligations->add(ObligationEnum::ClassTransition, "c{$number}.", "subject {$number}");
        }

        $violation = (new ObligationChecker($solver))->firstViolation([], 'true', $obligations);

        self::assertSame($expected, $violation?->subject);
        self::assertSame(SolverStatus::Satisfiable, $violation?->result->status);
        self::assertSame($queries, $solver->calls);
    }

    public function testCounterexampleViolatesTheNamedSubject(): void
    {
        $obligations = new ProofObligationCollector(new SymbolicSizeBudget());
        foreach (range(1, 4) as $number) {
            $obligations->add(ObligationEnum::ClassTransition, "c{$number}.", "subject {$number}");
        }

        $violation = (new ObligationChecker($this->solver(['c1.', 'c4.'], null)))->firstViolation([], 'true', $obligations);

        self::assertSame('subject 1', $violation?->subject);
        self::assertSame('c1.', $violation->result->model);
    }

    /**
     * @return iterable<string, array{int, list<string>, ?string, ?string, int}>
     */
    public static function violations(): iterable
    {
        yield 'only subject' => [1, ['c1.'], null, 'subject 1', 1];
        yield 'first of many' => [128, ['c1.', 'c70.'], null, 'subject 1', 8];
        yield 'last of many' => [128, ['c128.'], null, 'subject 128', 8];
        yield 'first of several violated' => [128, ['c70.', 'c90.'], null, 'subject 70', 8];
        yield 'uneven number' => [5, ['c5.'], null, 'subject 5', 4];
        yield 'undecided query ends the search' => [128, ['c128.'], 'c1.', null, 2];
    }

    public function testConditionWithoutSubjectLeavesTheViolationUnnamed(): void
    {
        $solver = $this->solver(['c1.'], null);
        $obligations = new ProofObligationCollector(new SymbolicSizeBudget());
        $obligations->add(ObligationEnum::ClassTransition, 'c1.');
        $obligations->add(ObligationEnum::ClassTransition, 'c2.', 'subject 2');

        $violation = (new ObligationChecker($solver))->firstViolation([], 'true', $obligations);

        self::assertNotNull($violation);
        self::assertNull($violation->subject);
        self::assertSame(1, $solver->calls);
    }

    /**
     * Creates a solver that finds the given conditions reachable and, after its first answer, cannot decide a query
     * containing another one.
     *
     * @param list<string> $violated Reachable conditions.
     */
    private function solver(array $violated, ?string $undecided): Solver
    {
        return new class ($violated, $undecided) implements Solver {
            public int $calls = 0;

            /**
             * @param list<string> $violated Reachable conditions.
             */
            public function __construct(private readonly array $violated, private readonly ?string $undecided) {}

            public function check(array $symbols, string $condition): SolverResult
            {
                $this->calls++;
                $reachable = array_filter($this->violated, static fn (string $violated): bool => str_contains($condition, $violated));

                return match (true) {
                    $this->calls > 1 && $this->undecided !== null && str_contains($condition, $this->undecided) => new SolverResult(SolverStatus::Unknown, null, 'timeout'),
                    $reachable !== [] => new SolverResult(SolverStatus::Satisfiable, implode(' ', $reachable)),
                    default => new SolverResult(SolverStatus::Unsatisfiable),
                };
            }
        };
    }
}
