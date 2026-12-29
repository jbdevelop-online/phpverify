<?php

declare(strict_types=1);

namespace PHPVerify\Contract\Data;

use PhpParser\NameContext;
use PhpParser\Node;
use PhpParser\Node\Name;
use PHPVerify\Contract\FunctionNameResolver;

/**
 * What names mean where a contract is written: the namespace and imports there, the class whose code contains it, and
 * the functions the analysed source declares.
 */
final readonly class LexicalScopeData
{
    /** Attribute of attribute and loop nodes, in which contracts are written. */
    private const string ATTRIBUTE = 'lexicalScope';

    /**
     * @param NameContext $names Namespace and imports.
     * @param Name\FullyQualified|null $class Class, interface or enum that `self` denotes; null where it denotes none that has a name.
     * @param FunctionNameResolver|null $functions Decides which function an unqualified name denotes; null where the other declarations are not known.
     */
    public function __construct(
        public NameContext $names,
        public ?Name\FullyQualified $class,
        public ?FunctionNameResolver $functions = null,
    ) {}

    /**
     * Returns the scope recorded for a node.
     *
     * @param Node $node Attribute or loop.
     * @return self|null Scope, or null when none was recorded.
     */
    public static function of(Node $node): ?self
    {
        $scope = $node->getAttribute(self::ATTRIBUTE);

        return $scope instanceof self ? $scope : null;
    }

    /**
     * Records this scope for a node.
     *
     * @param Node $node Attribute or loop.
     */
    public function record(Node $node): void
    {
        $node->setAttribute(self::ATTRIBUTE, $this);
    }

    /**
     * Returns the same scope for a source whose function declarations are known.
     *
     * @param FunctionNameResolver $functions Resolver of the file containing the contract.
     * @return self Scope.
     */
    public function withFunctions(FunctionNameResolver $functions): self
    {
        return new self($this->names, $this->class, $functions);
    }
}
