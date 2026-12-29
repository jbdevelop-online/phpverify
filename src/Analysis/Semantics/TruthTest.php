<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Semantics;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\FloatType;
use PHPVerify\Analysis\Type\NullableType;
use PHPVerify\Analysis\Type\TypeInterface;
use PHPVerify\Analysis\Type\UnionType;

/**
 * Which values PHP converts to a Boolean without a warning.
 *
 * PHP 8.5 warns about NAN. Older versions do not, but code proven for one supported version holds for all of them.
 */
final class TruthTest
{
    /**
     * Builds the condition that a value can be tested without a warning.
     *
     * @param ExpressionData $value Value of any type.
     * @return string Boolean SMT term.
     */
    public static function isSilent(ExpressionData $value): string
    {
        $type = $value->sort;

        return match (true) {
            $type instanceof FloatType => SmtBuilder::not(SmtBuilder::apply('fp.isNaN', $value->term)),
            $type instanceof NullableType => self::unless($type->nullness($value->term), self::isSilent(new ExpressionData($type->inner, SmtBuilder::nonNull($value->term)))),
            $type instanceof UnionType => SmtBuilder::and(...array_map(
                static fn (TypeInterface $member): string => $member instanceof FloatType
                    ? SmtBuilder::implies(UnionType::isMember($member, $value->term), self::isSilent($type->member($value, $member)))
                    : SmtBuilder::true(),
                $type->members,
            )),
            default => SmtBuilder::true(),
        };
    }

    /**
     * Requires a condition except where another holds.
     *
     * @param string $exception Boolean SMT term.
     * @param string $condition Boolean SMT term.
     * @return string Boolean SMT term.
     */
    private static function unless(string $exception, string $condition): string
    {
        return $condition === SmtBuilder::true() ? $condition : SmtBuilder::or($exception, $condition);
    }
}
