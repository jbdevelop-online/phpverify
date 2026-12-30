<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Compiler;

use PhpParser\Node\Expr;
use PhpParser\NodeFinder;
use PHPVerify\Analysis\Compiler\Rule\NextKeyRule;
use PHPVerify\Analysis\Compiler\Rule\OldRule;
use PHPVerify\Analysis\Compiler\Rule\PositionRule;
use PHPVerify\Analysis\Compiler\Rule\QueryCallRule;
use PHPVerify\Analysis\Data\ClassModelData;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\PropertyModelData;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Type\ObjectType;

/**
 * Compiler for contracts and loop annotations: the expression rules plus the reserved contract functions `\PHPVerify\position()`, `\PHPVerify\nextKey()` and `\PHPVerify\old()`, and calls of query methods.
 *
 * Contracts are specifications rather than executed code, so they may read properties of any visibility.
 */
class ContractExpressionCompiler extends ExpressionCompiler
{
    /**
     * Prepends the reserved contract functions and query calls to the expression rules.
     *
     * @inheritDoc
     */
    protected function defaultRules(): array
    {
        return [new PositionRule(), new NextKeyRule(), new OldRule(), new QueryCallRule(), ...parent::defaultRules()];
    }

    /**
     * Rejects also calls that a rule left out, as where a literal decides a condition, so that no unsupported call goes unnoticed.
     *
     * @inheritDoc
     */
    public function compileSideEffectFree(Expr $node, array $variables): ExpressionData
    {
        $compiled = parent::compileSideEffectFree($node, $variables);
        $skipped = (new NodeFinder())->findFirst([$node], fn ($call): bool => $call instanceof Expr\MethodCall && !$this->queries()->hasExpanded($call));

        return $skipped === null ? $compiled : throw new UnsupportedException('Unsupported call in a contract: it is never evaluated.');
    }

    /**
     * Allows contracts to read properties of any visibility.
     *
     * @inheritDoc
     */
    public function allowsRead(PropertyModelData $property, ClassModelData $class): bool
    {
        return true;
    }

    /**
     * Finds the property a name denotes in a contract: the one of the receiver's class, whichever code relies on it.
     *
     * @param ObjectType $type Type of the receiver.
     * @param string $name Property name.
     * @return PropertyModelData Property.
     * @throws UnsupportedException When the class has none or it cannot be modelled.
     */
    public function property(ObjectType $type, string $name): PropertyModelData
    {
        $class = $type->model();

        return $class->property($name) ?? throw new UnsupportedException($class->unavailable[$name] ?? "Unsupported access to undeclared property {$class->name}::\${$name}.");
    }

    /**
     * Allows contracts to read class constants of any visibility.
     *
     * @inheritDoc
     */
    public function restrictsConstants(): bool
    {
        return false;
    }
}
