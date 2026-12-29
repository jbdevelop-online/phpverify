<?php

declare(strict_types=1);

namespace PHPVerify\Contract;

use PhpParser\NameContext;
use PhpParser\NodeVisitor\NameResolver;

/**
 * Resolves the names of a contract expression with the namespace and imports of the place where it is written, which the expression itself does not repeat.
 */
final class ContractNameResolver extends NameResolver
{
    /**
     * @param NameContext $names Namespace and imports.
     */
    public function __construct(NameContext $names)
    {
        parent::__construct();
        $this->nameContext = $names;
    }

    /**
     * Keeps the given namespace and imports, which the parent class would discard.
     *
     * @inheritDoc
     */
    public function beforeTraverse(array $nodes): ?array
    {
        return null;
    }
}
