<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler;

use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Call\QueryResolverInterface;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Exception\UnsupportedException;

/**
 * The query methods the contracts of one analysis may call, and the declaration whose contract is compiled, which
 * decides the methods it may access.
 */
final class QueryScope
{
    private ?QueryResolverInterface $resolver = null;

    private Stmt\Function_|Stmt\ClassMethod|null $owner = null;

    private int $expansions = 0;

    private int $depth = 0;

    /** @var \WeakMap<Expr\MethodCall, true> */
    private \WeakMap $expanded;

    public function __construct()
    {
        $this->expanded = new \WeakMap();
    }

    /**
     * Starts a new analysis.
     *
     * @param QueryResolverInterface|null $resolver Resolver of queries; null makes them unsupported.
     * @param Stmt\Function_|Stmt\ClassMethod|null $owner Declaration whose contract is compiled first.
     */
    public function begin(?QueryResolverInterface $resolver = null, Stmt\Function_|Stmt\ClassMethod|null $owner = null): void
    {
        $this->resolver = $resolver;
        $this->owner = $owner;
        $this->expansions = 0;
        $this->depth = 0;
        $this->expanded = new \WeakMap();
    }

    /**
     * Returns the declaration whose contract is compiled.
     *
     * @return Stmt\Function_|Stmt\ClassMethod|null Declaration, or null where none is known.
     */
    public function owner(): Stmt\Function_|Stmt\ClassMethod|null
    {
        return $this->owner;
    }

    /**
     * Runs a compilation of another declaration's contract.
     *
     * @template T
     * @param Stmt\Function_|Stmt\ClassMethod $owner Declaration the contract belongs to.
     * @param \Closure(): T $compilation Compilation to run.
     * @return T Result of the compilation.
     */
    public function ownedBy(Stmt\Function_|Stmt\ClassMethod $owner, \Closure $compilation): mixed
    {
        $outer = $this->owner;
        $this->owner = $owner;
        try {
            return $compilation();
        } finally {
            $this->owner = $outer;
        }
    }

    /**
     * Replaces a query by its value, within the limits on how many are expanded and how deeply they nest.
     *
     * @param Expr\MethodCall $call Query.
     * @param list<ExpressionData> $operands Receiver, then the arguments.
     * @param ExpressionCompiler $compiler Contract compiler.
     * @return ExpressionData Exact value.
     * @throws UnsupportedException When the method is not a supported query or a limit is exceeded.
     */
    public function expand(Expr\MethodCall $call, array $operands, ExpressionCompiler $compiler): ExpressionData
    {
        $resolver = $this->resolver ?? throw new UnsupportedException('Unsupported call in a contract: ' . $call->getType() . ' is not available here.');
        if (++$this->expansions > $compiler->limits()->maxQueryExpansions() || $this->depth >= $compiler->limits()->maxQueryDepth()) {
            throw new UnsupportedException('Query expansion limit exceeded.');
        }

        ++$this->depth;
        try {
            $value = $resolver->query($call, $operands, $compiler);
        } finally {
            --$this->depth;
        }
        $this->expanded[$call] = true;

        return $value;
    }

    /**
     * Tells whether a query was replaced by its value.
     *
     * @param Expr\MethodCall $call Call in a contract.
     * @return bool False also when a rule skipped the call.
     */
    public function hasExpanded(Expr\MethodCall $call): bool
    {
        return isset($this->expanded[$call]);
    }
}
