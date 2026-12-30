<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Smt;

use PHPVerify\Analysis\Enum\TypeKindEnum;
use PHPVerify\Analysis\Semantics\FloatSemantics;

/**
 * SMT representation of a value that may be of several types: a tagged union with one constructor per kind of value.
 *
 * The dots in the names keep them apart from those of variables. Cases of enums have a constructor of their own, since they are compared by class and case; `val.object` holds a reference.
 */
final class ValueSmt
{
    public const string SORT = 'Value';

    /**
     * Declares the data type.
     *
     * @return string SMT command, valid after the declarations of arrays.
     */
    public static function declaration(): string
    {
        return '(declare-datatypes ((Value 0)) (((val.null) (val.bool (of.bool Bool)) (val.int (of.int Int)) (val.float (of.float ' . FloatSemantics::SORT . ')) (val.string (of.string String)) '
            . '(val.array (of.array (PhpArray Value))) (val.enum (of.enum String) (of.case Int)) (val.object (of.object Int)) (val.resource (of.resource Int)))))';
    }

    /**
     * Wraps a value of a kind.
     *
     * @param TypeKindEnum $kind Kind.
     * @param string $term Term of the value in the representation of the kind; not used for null.
     * @return string Term of sort Value.
     */
    public static function wrap(TypeKindEnum $kind, string $term): string
    {
        return $kind === TypeKindEnum::Null ? 'val.null' : SmtBuilder::apply("val.{$kind->value}", $term);
    }

    /**
     * Returns the content of a value known to be of a kind.
     *
     * @param TypeKindEnum $kind Kind other than null.
     * @param string $value Term of sort Value.
     * @return string Term in the representation of the kind.
     */
    public static function content(TypeKindEnum $kind, string $value): string
    {
        return SmtBuilder::apply("of.{$kind->value}", $value);
    }

    /**
     * Tests whether a value is of a kind.
     *
     * @param TypeKindEnum $kind Kind.
     * @param string $value Term of sort Value.
     * @return string Boolean SMT term.
     */
    public static function is(TypeKindEnum $kind, string $value): string
    {
        $test = self::has("val.{$kind->value}", $value);

        return $kind === TypeKindEnum::Object ? SmtBuilder::or($test, self::has('val.enum', $value)) : $test;
    }

    /**
     * Wraps a case of an enum.
     *
     * @param string $enum Lower-case fully qualified name of the enum.
     * @param string $case Position of the case.
     * @return string Term of sort Value.
     */
    public static function enumCase(string $enum, string $case): string
    {
        return SmtBuilder::apply('val.enum', SmtBuilder::string($enum), $case);
    }

    /**
     * Tests whether a value is a case of an enum.
     *
     * @param string $enum Lower-case fully qualified name of the enum.
     * @param string $value Term of sort Value.
     * @return string Boolean SMT term.
     */
    public static function isEnum(string $enum, string $value): string
    {
        return SmtBuilder::and(self::has('val.enum', $value), SmtBuilder::apply('=', SmtBuilder::apply('of.enum', $value), SmtBuilder::string($enum)));
    }

    /**
     * Tests the constructor of a value, deciding what its form shows, so that a test of a chosen value tells what was chosen.
     *
     * @param string $constructor Constructor.
     * @param string $value Term of sort Value.
     * @return string Boolean SMT term.
     */
    private static function has(string $constructor, string $value): string
    {
        $parts = SmtTerm::parts($value);
        if ($parts[0] === 'ite' && count($parts) === 4) {
            [, $test, $first, $second] = $parts;
            $known = array_filter([$first, $second], static fn (string $branch): bool => preg_match('/^\(?val\./', $branch) === 1);

            if ($known === []) {
                return "((_ is {$constructor}) {$value})";
            }
            $ways = array_filter([[$test, self::has($constructor, $first)], [SmtBuilder::not($test), self::has($constructor, $second)]], static fn (array $way): bool => $way[1] !== SmtBuilder::false());

            return SmtBuilder::or(...array_map(static fn (array $way): string => SmtBuilder::and(...$way), array_values($ways)));
        }

        return match (true) {
            $parts[0] === $constructor => SmtBuilder::true(),
            str_starts_with($parts[0], 'val.') && ($value === 'val.null' || count($parts) > 1) => SmtBuilder::false(),
            default => "((_ is {$constructor}) {$value})",
        };
    }
}
