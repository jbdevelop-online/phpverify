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
 * time(), date() and strtotime(), which depend on the clock and the time zone: each call may give any value of its type.
 */
final readonly class ClockFunction implements BuiltinFunctionInterface
{
    /** Letters date() replaces by at least one character. */
    private const string DATE_LETTERS = 'dDjlNSwzWFmMntLoYyaABgGhHisuveIOPpTZcrU';

    /**
     * @param string $name Function name.
     * @param int $least Fewest arguments.
     * @param int $most Most arguments.
     */
    public function __construct(private string $name, private int $least, private int $most) {}

    /**
     * Creates the supported functions.
     *
     * @return list<self> Functions.
     */
    public static function defaults(): array
    {
        return [new self('time', 0, 0), new self('date', 1, 2), new self('strtotime', 1, 2)];
    }

    /** @inheritDoc */
    public function name(): string
    {
        return $this->name;
    }

    /** @inheritDoc */
    public function accepts(int $arguments): bool
    {
        return $arguments >= $this->least && $arguments <= $this->most;
    }

    /** @inheritDoc */
    public function compile(array $arguments, ExpressionCompiler $compiler): ExpressionData
    {
        $evaluation = $compiler->evaluation();
        $number = $evaluation->nextOpenValue() ?? throw new UnsupportedException("Unsupported call to {$this->name}() in a contract: its result depends on when it is called.");
        $evaluation->approximate();
        $safe = SmtBuilder::and(...array_map(static fn (ExpressionData $argument): string => $argument->safe, $arguments));
        if ($arguments !== []) {
            $arguments[0]->requireSort(new ByteStringType());
        }
        if (isset($arguments[1])) {
            $arguments[1]->requireSort(SortEnum::Int);
        }

        return $this->name === 'date' ? $this->date($arguments[0], $number, $safe, $compiler) : $this->instant($number, $safe, $compiler);
    }

    /**
     * Returns any int, or for strtotime() false too.
     *
     * @param int $number Number of the open value.
     * @param string $safe Safety of the arguments.
     * @param ExpressionCompiler $compiler Compiler receiving the domain of the value.
     * @return ExpressionData Result.
     */
    private function instant(int $number, string $safe, ExpressionCompiler $compiler): ExpressionData
    {
        $result = $this->name === 'time'
            ? new ExpressionData(SortEnum::Int, "(open_int {$number})", $safe)
            : new ExpressionData(UnionType::of([SortEnum::Int, SortEnum::Bool], false), "(open_value {$number})", $safe);
        $compiler->heaps()->assume($result->sort->domain($result->term, $compiler->integers()));

        return $result;
    }

    /**
     * Returns any string, which is not empty where the format is a literal with a letter for a part of the date.
     *
     * @param ExpressionData $format Format.
     * @param int $number Number of the open value.
     * @param string $safe Safety of the arguments.
     * @param ExpressionCompiler $compiler Compiler receiving what is known of the value.
     * @return ExpressionData Result.
     */
    private function date(ExpressionData $format, int $number, string $safe, ExpressionCompiler $compiler): ExpressionData
    {
        $text = new ExpressionData(new ByteStringType(), "(open_string {$number})", $safe);
        $isFilled = strpbrk(SmtTerm::stringValue($format->term) ?? '', self::DATE_LETTERS) !== false;
        $compiler->heaps()->assume(SmtBuilder::and(
            $text->sort->domain($text->term, $compiler->integers()),
            $isFilled ? SmtBuilder::apply('<', '0', ByteStringType::length($text->term)) : SmtBuilder::true(),
        ));

        return $text;
    }
}
