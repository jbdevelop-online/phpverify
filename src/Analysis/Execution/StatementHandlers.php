<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution;

use PhpParser\Node\Stmt;
use PHPVerify\Analysis\Exception\UnsupportedException;

/**
 * Chooses the handler that executes a statement.
 */
final readonly class StatementHandlers
{
    /**
     * @param list<StatementHandlerInterface> $handlers Handlers in priority order.
     */
    public function __construct(private array $handlers) {}

    /**
     * Finds the first handler supporting the statement.
     *
     * @param Stmt $statement PHP statement node.
     * @return StatementHandlerInterface Matching handler.
     * @throws UnsupportedException When no handler matches; it names the expression of an expression statement.
     */
    public function for(Stmt $statement): StatementHandlerInterface
    {
        foreach ($this->handlers as $handler) {
            if ($handler->supports($statement)) {
                return $handler;
            }
        }

        throw new UnsupportedException($statement instanceof Stmt\Expression
            ? 'Unsupported expression statement: ' . $statement->expr->getType()
            : 'Unsupported statement: ' . $statement->getType());
    }
}
