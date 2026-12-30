<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Exception\UnsupportedException;

/**
 * Finds every construct of a body that the analysis does not support by its kind, since exploring the body stops at the first.
 *
 * What depends on types or on the path, such as an unsupported conversion, is not among them.
 */
final readonly class ObstacleScanner
{
    /**
     * @param StatementHandlers $handlers Handlers of the engine.
     * @param ExpressionCompiler $compiler Compiler of the engine.
     */
    public function __construct(private StatementHandlers $handlers, private ExpressionCompiler $compiler) {}

    /**
     * Finds the unsupported constructs.
     *
     * @param list<Stmt> $statements Function body.
     * @param \Closure(Expr): void $assertCallable Throws for a call that is not supported whatever the types are.
     * @return list<UnsupportedException> One for each, with its line, in source order.
     */
    public function scan(array $statements, \Closure $assertCallable): array
    {
        $found = [];
        $pending = array_reverse($statements);
        while ($pending !== []) {
            $node = array_pop($pending);
            try {
                $this->assertSupported($node, $assertCallable);
            } catch (UnsupportedException $exception) {
                $found[] = $exception->locate($node->getStartLine());
                $node = $node instanceof Stmt\Expression ? $node->expr : $node;
            }
            $isApart = $node instanceof FunctionLike || $node instanceof Stmt\ClassLike;
            $pending = $isApart ? $pending : [...$pending, ...array_reverse(ExpressionCompiler::children($node))];
        }

        return $found;
    }

    /**
     * Requires the analysis to support a construct of this kind.
     *
     * @param Node $node Statement, expression, or part of one that its handler or rule reads.
     * @param \Closure(Expr): void $assertCallable Throws for a call that is not supported whatever the types are.
     * @throws UnsupportedException When it does not.
     */
    private function assertSupported(Node $node, \Closure $assertCallable): void
    {
        $isPart = ($node instanceof Stmt\Class_ && $node->isAnonymous()) || $node instanceof Stmt\ElseIf_ || $node instanceof Stmt\Else_ || $node instanceof Stmt\Case_ || $node instanceof Stmt\Catch_ || $node instanceof Stmt\Finally_;
        if ($node instanceof Stmt && !$isPart) {
            $this->handlers->for($node);
        }
        $isNewElement = $node instanceof Expr\ArrayDimFetch && $node->dim === null;
        if ($node instanceof Expr && !$isNewElement && !$node instanceof Expr\List_) {
            $this->compiler->assertSupported($node);
        }
        if ($node instanceof Expr\CallLike) {
            $assertCallable($node);
        }
    }
}
