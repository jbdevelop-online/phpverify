<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Data;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\PrettyPrinter\Standard;
use PHPVerify\Analysis\Smt\SmtBuilder;

/**
 * An operation of the source that PHP evaluates as modelled only under a condition.
 */
final readonly class OperationData
{
    private const int LONGEST = 80;

    /**
     * @param Expr $node Operation.
     * @param list<string> $facts Boolean SMT conditions that hold where it is evaluated.
     * @param string $safe Boolean SMT condition under which it and its operands are evaluated as modelled.
     */
    public function __construct(public Expr $node, private array $facts, private string $safe) {}

    /**
     * Builds the condition that the operation is reached and may not be evaluated as modelled.
     *
     * @return string Boolean SMT term.
     */
    public function violation(): string
    {
        return SmtBuilder::and(...[...$this->facts, SmtBuilder::not($this->safe)]);
    }

    /**
     * Returns the line of the operation.
     *
     * @return int|null Line, or null for an operation the source does not contain.
     */
    public function line(): ?int
    {
        return $this->node->getStartLine() > 0 ? $this->node->getStartLine() : null;
    }

    /**
     * Shows the operation and explains what may go wrong when PHP evaluates it.
     *
     * @return string One sentence.
     */
    public function explanation(): string
    {
        $code = (string) preg_replace('/\s+/', ' ', (new Standard())->prettyPrintExpr($this->node));

        return '`' . (strlen($code) > self::LONGEST ? mb_strcut($code, 0, self::LONGEST, 'UTF-8') . '…' : $code) . '`: ' . match (true) {
            $this->node instanceof BinaryOp\Plus, $this->node instanceof BinaryOp\Minus, $this->node instanceof BinaryOp\Mul, $this->node instanceof Expr\UnaryMinus => 'the result may not fit into an int',
            $this->node instanceof BinaryOp\Div => 'the divisor may be zero, or the result may not be an int',
            $this->node instanceof BinaryOp\Mod => 'the divisor may be zero',
            $this->node instanceof BinaryOp\ShiftLeft, $this->node instanceof BinaryOp\ShiftRight => 'the number of bits may be negative, or the result may not fit into an int',
            $this->node instanceof Expr\ArrayDimFetch => 'the key may not exist',
            $this->node instanceof Expr\PropertyFetch && $this->node->var instanceof Expr\Variable && $this->node->var->name === 'this' => 'the property may be uninitialized',
            $this->node instanceof Expr\PropertyFetch => 'the object may be null, or the property may be uninitialized',
            $this->node instanceof Expr\FuncCall => 'the function may reject the arguments, or its result may not fit into its type',
            default => 'PHP may report an error, or convert a value to another type',
        } . '.';
    }
}
