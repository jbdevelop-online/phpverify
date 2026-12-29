<?php

declare(strict_types=1);

namespace PHPVerify\Generation\Value;

use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\HeapData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Semantics\FloatSemantics;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\ByteStringType;
use PHPVerify\Analysis\Type\FloatType;
use PHPVerify\Analysis\Type\NullType;
use PHPVerify\Analysis\Type\TypeInterface;

/**
 * An int, float, bool or byte string, or null.
 */
final readonly class ScalarValue implements TermValueInterface
{
    /**
     * @param int|float|bool|string|null $value PHP value.
     */
    public function __construct(public int|float|bool|string|null $value) {}

    /** @inheritDoc */
    public function equals(ExpressionData $symbol, ?HeapData $heap = null): string
    {
        return $symbol->sort->identical($symbol->term, $this->term($symbol->sort));
    }

    /** @inheritDoc */
    public function term(TypeInterface $type): string
    {
        $value = match (true) {
            $this->value === null => NullType::value(),
            is_int($this->value) => new ExpressionData(SortEnum::Int, SmtBuilder::integer($this->value)),
            is_float($this->value) => new ExpressionData(new FloatType(), FloatSemantics::literal($this->value)),
            is_bool($this->value) => new ExpressionData(SortEnum::Bool, $this->value ? SmtBuilder::true() : SmtBuilder::false()),
            default => new ExpressionData(new ByteStringType(), SmtBuilder::string($this->value)),
        };

        return $value->convertTo($type)->term;
    }

    /** @inheritDoc */
    public function code(): string
    {
        return match (true) {
            $this->value === null => 'null',
            $this->value === PHP_INT_MAX => '\PHP_INT_MAX',
            $this->value === PHP_INT_MIN => '\PHP_INT_MIN',
            is_float($this->value) && !is_finite($this->value) => is_nan($this->value) ? '\NAN' : ($this->value > 0 ? '\INF' : '-\INF'),
            is_string($this->value) && preg_match('/^[\x20-\x7e]*$/D', $this->value) !== 1 => self::escaped($this->value),
            default => var_export($this->value, true),
        };
    }

    /**
     * Writes a string with bytes other than printable ASCII as escape sequences.
     *
     * @param string $value Bytes.
     * @return string Double-quoted PHP string.
     */
    private static function escaped(string $value): string
    {
        $characters = array_map(static fn (string $byte): string => match (true) {
            in_array($byte, ['"', '\\', '$'], true) => '\\' . $byte,
            preg_match('/^[\x20-\x7e]$/D', $byte) === 1 => $byte,
            default => sprintf('\x%02x', ord($byte)),
        }, str_split($value));

        return '"' . implode('', $characters) . '"';
    }
}
