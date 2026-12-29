<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Type;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Enum\TypeKindEnum;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Smt\ValueSmt;

/**
 * Values of a known kind of which nothing else is known: objects of any class, resources, and arrays nested too deeply.
 *
 * They can be passed on, returned and told from values of other kinds. Their terms are of the sort of values of any type.
 */
final readonly class OpaqueType extends AbstractOpaqueType
{
    /**
     * @param TypeKindEnum $kind Kind of the values.
     */
    public function __construct(public TypeKindEnum $kind) {}

    /** @inheritDoc */
    public function name(): string
    {
        return $this->kind->value;
    }

    /** @inheritDoc */
    public function smtSort(): string
    {
        return ValueSmt::SORT;
    }

    /** @inheritDoc */
    public function identical(string $left, string $right): string
    {
        return $this->kind === TypeKindEnum::Array ? throw $this->unsupported('compared') : SmtBuilder::apply('=', $left, $right);
    }

    /** @inheritDoc */
    public function equals(TypeInterface $other): bool
    {
        return $other instanceof self && $other->kind === $this->kind;
    }

    /** @inheritDoc */
    public function accept(ExpressionData $value): ExpressionData
    {
        return $value->requireSort($this);
    }
}
