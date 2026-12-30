<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler\Builtin;

use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Smt\SmtTerm;
use PHPVerify\Analysis\Type\ByteStringType;
use PHPVerify\Analysis\Type\UnionType;

/**
 * preg_match() with a literal pattern and without captured groups: 1, 0, or false where PHP gives up the search.
 *
 * Which strings match is not modelled, only that the same pattern and string give the same result.
 */
final readonly class PregMatchFunction implements BuiltinFunctionInterface
{
    /** @inheritDoc */
    public function name(): string
    {
        return 'preg_match';
    }

    /** @inheritDoc */
    public function accepts(int $arguments): bool
    {
        return $arguments === 2;
    }

    /** @inheritDoc */
    public function compile(array $arguments, ExpressionCompiler $compiler): ExpressionData
    {
        [$pattern, $subject] = array_map(static fn (ExpressionData $argument): ExpressionData => $argument->requireSort(new ByteStringType()), $arguments);
        $literal = SmtTerm::stringValue($pattern->term);
        if ($literal === null || !self::isPattern($literal)) {
            throw new UnsupportedException('Unsupported call to preg_match(): the pattern must be a literal that PHP accepts.');
        }
        $compiler->evaluation()->approximate();
        $result = new ExpressionData(UnionType::of([SortEnum::Int, SortEnum::Bool], false), "(approx_match {$pattern->term} {$subject->term})", $subject->safe);
        $count = UnionType::content(SortEnum::Int, $result->term);
        $compiler->heaps()->assume(SmtBuilder::and(
            $result->sort->domain($result->term, $compiler->integers()),
            SmtBuilder::implies(UnionType::isMember(SortEnum::Int, $result->term), SmtBuilder::or(SmtBuilder::apply('=', $count, '0'), SmtBuilder::apply('=', $count, '1'))),
        ));

        return $result;
    }

    /**
     * Tells whether PHP compiles a pattern without a warning.
     *
     * @param string $pattern Pattern with delimiters.
     * @return bool False for an invalid one.
     */
    private static function isPattern(string $pattern): bool
    {
        $warns = false;
        set_error_handler(static function () use (&$warns): bool {
            return $warns = true;
        });
        try {
            return preg_match($pattern, '') !== false && !$warns;
        } finally {
            restore_error_handler();
        }
    }
}
