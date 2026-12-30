<?php

declare(strict_types=1);

namespace PHPVerify\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPVerify\Solver\MemoizingSolver;
use PHPVerify\Solver\Solver;
use PHPVerify\Solver\SolverResult;
use PHPVerify\Solver\SolverStatus;

final class MemoizingSolverTest extends TestCase
{
    /**
     * @param list<SolverResult> $answers
     * @param list<array{array<string, string>, string}> $queries
     */
    #[DataProvider('queries')]
    public function testOnlyAnsweredQueriesAreRemembered(array $answers, array $queries, int $asked, int $capacity = 10): void
    {
        $inner = new class ($answers) implements Solver {
            public int $asked = 0;

            /** @param list<SolverResult> $answers */
            public function __construct(private readonly array $answers) {}

            public function check(array $variables, string $formula): SolverResult
            {
                return $this->answers[$this->asked++];
            }
        };
        $solver = new MemoizingSolver($inner, $capacity);
        foreach ($queries as [$variables, $formula]) {
            $result = $solver->check($variables, $formula);
        }

        self::assertSame($asked, $inner->asked);
        self::assertSame(end($answers), $result);
    }

    /** @return iterable<string, array{0: list<SolverResult>, 1: list<array{array<string, string>, string}>, 2: int, 3?: int}> */
    public static function queries(): iterable
    {
        $sat = new SolverResult(SolverStatus::Satisfiable, '((v_x 1))');
        $unsat = new SolverResult(SolverStatus::Unsatisfiable);
        $undecided = new SolverResult(SolverStatus::Unknown, diagnostic: 'timeout');
        $failed = new SolverResult(SolverStatus::Unknown, diagnostic: 'broken', failed: true);
        $query = [['v_x' => 'Int'], '(> v_x 0)'];

        yield 'repeated query' => [[$sat], [$query, $query, $query], 1];
        yield 'undecided query' => [[$undecided], [$query, $query], 1];
        yield 'failure is asked again' => [[$failed, $sat], [$query, $query, $query], 2];
        yield 'other formula' => [[$sat, $unsat], [$query, [['v_x' => 'Int'], '(< v_x 0)']], 2];
        yield 'other sort' => [[$sat, $unsat], [$query, [['v_x' => 'Bool'], '(> v_x 0)']], 2];
        yield 'forgotten beyond the capacity' => [[$sat, $unsat, $sat], [$query, [[], 'false'], $query], 3, 1];
    }
}
