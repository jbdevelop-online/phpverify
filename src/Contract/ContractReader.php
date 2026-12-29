<?php

declare(strict_types=1);

namespace PHPVerify\Contract;

use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\Parser;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Contract\Data\ContractExpressionData;
use PHPVerify\Contract\Data\ContractsData;
use PHPVerify\Contract\Data\LexicalScopeData;
use PHPVerify\Contract\Enum\ContractKindEnum;
use PHPVerify\Contract\Data\FrameTargetData;
use PHPVerify\Contract\Data\ThrowsClauseData;
use PHPVerify\Ensures;
use PHPVerify\Invariant;
use PHPVerify\Modifies;
use PHPVerify\Requires;
use PHPVerify\Throws;
use PHPVerify\Transition;

/**
 * Reads contract attributes from a function and parses their expressions.
 */
class ContractReader
{
    /**
     * @param Parser $parser Parser for contract expressions.
     */
    public function __construct(private readonly Parser $parser) {}

    /**
     * Tells whether the function declares at least one contract attribute.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Function declaration.
     * @return bool True when a contract attribute is present.
     */
    public function hasContract(Stmt\Function_|Stmt\ClassMethod $function): bool
    {
        foreach ($this->attributes($function) as $attribute) {
            if ($this->kindOf($attribute) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Collects the function's preconditions, postconditions, modification targets and permitted exceptions.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Function declaration.
     * @return ContractsData Contract expressions in declaration order.
     * @throws UnsupportedException When an attribute is malformed, a transition is declared or no postcondition exists.
     */
    public function read(Stmt\Function_|Stmt\ClassMethod $function): ContractsData
    {
        if ($this->attributesOf($function, ContractKindEnum::Transition) !== []) {
            throw new UnsupportedException('Unsupported transition: declare it on the class.');
        }

        return $this->contracts(
            $this->expressionsOf($function, ContractKindEnum::Requires),
            $this->expressionsOf($function, ContractKindEnum::Ensures),
            array_map(fn (ContractExpressionData $target): FrameTargetData => $this->frameTarget($target->text), $this->expressionsOf($function, ContractKindEnum::Modifies)),
            array_map($this->throwsClause(...), $this->attributesOf($function, ContractKindEnum::Throws)),
        );
    }

    /**
     * Lists the method calls in a declaration's contract, for ordering verification callees first.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Declaration.
     * @return list<Expr\MethodCall> Calls in expressions that can be parsed; reading the contract reports the others.
     */
    public function methodCalls(Stmt\Function_|Stmt\ClassMethod $function): array
    {
        return array_values((new NodeFinder())->findInstanceOf($this->expressions($function), Expr\MethodCall::class));
    }

    /**
     * Lists the expressions of all contracts of a declaration.
     *
     * @param Stmt\Function_|Stmt\ClassMethod|Stmt\ClassLike $declaration Declaration.
     * @return list<Expr> Expressions that can be parsed; reading the contract reports the others.
     */
    public function expressions(Stmt\Function_|Stmt\ClassMethod|Stmt\ClassLike $declaration): array
    {
        $expressions = [];
        foreach (array_filter($this->attributes($declaration), fn (Node\Attribute $attribute): bool => $this->kindOf($attribute) !== null) as $contract) {
            foreach ((new NodeFinder())->findInstanceOf([$contract], Node\Scalar\String_::class) as $expression) {
                try {
                    $expressions[] = $this->parse(new ContractExpressionData($expression->value, LexicalScopeData::of($contract)));
                } catch (UnsupportedException | Error) {
                    continue;
                }
            }
        }

        return $expressions;
    }

    /**
     * Lists the expressions of one contract kind in declaration order.
     *
     * @param Stmt\Function_|Stmt\ClassMethod|Stmt\ClassLike $function Declaration.
     * @param ContractKindEnum $kind Contract kind to collect.
     * @return list<ContractExpressionData> Contract expressions.
     * @throws UnsupportedException When a matching attribute has no single literal string.
     */
    private function expressionsOf(Stmt\Function_|Stmt\ClassMethod|Stmt\ClassLike $function, ContractKindEnum $kind): array
    {
        return array_map($this->expressionOf(...), $this->attributesOf($function, $kind));
    }

    /**
     * Lists the attributes of one contract kind in declaration order.
     *
     * @param Stmt\Function_|Stmt\ClassMethod|Stmt\ClassLike $declaration Declaration.
     * @param ContractKindEnum $kind Contract kind to collect.
     * @return list<Node\Attribute> Matching attributes.
     */
    private function attributesOf(Stmt\Function_|Stmt\ClassMethod|Stmt\ClassLike $declaration, ContractKindEnum $kind): array
    {
        return array_values(array_filter($this->attributes($declaration), fn (Node\Attribute $attribute): bool => $this->kindOf($attribute) === $kind));
    }

    /**
     * Reads a permitted exception: `X::class` and an optional literal condition named or placed second.
     *
     * @param Node\Attribute $attribute Throws attribute.
     * @return ThrowsClauseData Permitted class and condition.
     * @throws UnsupportedException For any other form.
     */
    private function throwsClause(Node\Attribute $attribute): ThrowsClauseData
    {
        $arguments = [];
        foreach ($attribute->args as $index => $argument) {
            $arguments[$argument->name?->toString() ?? ['exception', 'ensures'][$index] ?? $index] = $argument->unpack ? null : $argument->value;
        }
        $class = $arguments['exception'] ?? null;
        $ensures = $arguments['ensures'] ?? null;
        $complete = count($arguments) === count($attribute->args) && array_diff_key($arguments, ['exception' => true, 'ensures' => true]) === [];

        return $complete
            && $class instanceof Expr\ClassConstFetch && $class->class instanceof Node\Name && $class->name instanceof Node\Identifier && $class->name->toLowerString() === 'class'
            && (!array_key_exists('ensures', $arguments) || $ensures instanceof Node\Scalar\String_)
            ? new ThrowsClauseData($class->class, new ContractExpressionData($ensures->value ?? 'true', LexicalScopeData::of($attribute)))
            : throw new UnsupportedException('Throws requires an exception class written as X::class and optionally one literal string.');
    }

    /**
     * Reads and parses the invariants a class declares.
     *
     * @param Stmt\Class_ $class Class declaration.
     * @return list<Expr> Invariant expressions over `$this`.
     * @throws UnsupportedException When an invariant is not one literal expression.
     */
    public function invariants(Stmt\Class_ $class): array
    {
        return array_map($this->parse(...), $this->expressionsOf($class, ContractKindEnum::Invariant));
    }

    /**
     * Tells whether a class, interface, trait or enum declares transitions, supported there or not.
     *
     * @param Stmt\ClassLike $class Declaration.
     * @return bool True when a transition attribute is present.
     */
    public function hasTransitions(Stmt\ClassLike $class): bool
    {
        return $this->attributesOf($class, ContractKindEnum::Transition) !== [];
    }

    /**
     * Reads and parses the transitions a class declares.
     *
     * @param Stmt\Class_ $class Class declaration.
     * @return array<string, Expr> Transition expressions over `$this` and its entry state, by their text.
     * @throws UnsupportedException When a transition is not one literal expression.
     */
    public function transitions(Stmt\Class_ $class): array
    {
        $expressions = $this->expressionsOf($class, ContractKindEnum::Transition);

        return array_combine(array_map(static fn (ContractExpressionData $expression): string => $expression->text, $expressions), array_map($this->parse(...), $expressions));
    }

    /**
     * Parses one contract expression and resolves its names as PHP would where it is written.
     *
     * @param ContractExpressionData|string $expression Contract expression; a string has no scope, so names in it must be fully qualified.
     * @return Expr Parsed expression node.
     * @throws UnsupportedException When the text is not exactly one expression or names a class relative to an unknown or late-bound one.
     */
    public function parse(ContractExpressionData|string $expression): Expr
    {
        [$text, $scope] = is_string($expression) ? [$expression, null] : [$expression->text, $expression->scope];
        $nodes = $this->parser->parse('<?php return ' . $text . ';') ?? [];
        if (count($nodes) !== 1 || !$nodes[0] instanceof Stmt\Return_ || $nodes[0]->expr === null) {
            throw new UnsupportedException('Contract must contain exactly one expression.');
        }

        if ($scope !== null) {
            $nodes = (new NodeTraverser(new ContractNameResolver($scope->names), new SelfTypeResolver(class: $scope->class)))->traverse($nodes);
            $scope->functions?->resolve(array_values($nodes));
        }
        $parsed = $nodes[0] instanceof Stmt\Return_ && $nodes[0]->expr !== null ? $nodes[0]->expr : throw new \LogicException('Resolving names removed the expression.');
        $relative = (new NodeFinder())->findFirst($parsed, static fn (Node $node): bool => $node instanceof Node\Name && $node->isSpecialClassName());

        return $relative instanceof Node\Name
            ? throw new UnsupportedException("Unsupported relative class name {$relative->toString()} in a contract, which callers evaluate too: write the fully qualified name.")
            : $parsed;
    }

    /**
     * Maps lowercase attribute class names to contract kinds; override to accept other attributes.
     *
     * @return array<string, ContractKindEnum> Lowercase class name mapped to kind.
     */
    protected function attributeKinds(): array
    {
        return [
            strtolower(Requires::class) => ContractKindEnum::Requires,
            strtolower(Ensures::class) => ContractKindEnum::Ensures,
            strtolower(Modifies::class) => ContractKindEnum::Modifies,
            strtolower(Invariant::class) => ContractKindEnum::Invariant,
            strtolower(Throws::class) => ContractKindEnum::Throws,
            strtolower(Transition::class) => ContractKindEnum::Transition,
        ];
    }

    /**
     * Lists the argument names accepted for the contract expression.
     *
     * @return list<string> Named-argument names.
     */
    protected function argumentNames(): array
    {
        return ['expression', 'target'];
    }

    /**
     * Builds the contract set, requiring at least one postcondition.
     *
     * @param list<ContractExpressionData> $requires Precondition expressions.
     * @param list<ContractExpressionData> $ensures Postcondition expressions.
     * @param list<FrameTargetData> $modifies Declared modification targets.
     * @param list<ThrowsClauseData> $throws Permitted exceptions.
     * @return ContractsData Contract set.
     * @throws UnsupportedException When no postcondition exists.
     */
    private function contracts(array $requires, array $ensures, array $modifies, array $throws): ContractsData
    {
        return $ensures === []
            ? throw new UnsupportedException('At least one postcondition is required.')
            : new ContractsData($requires, $ensures, $modifies, $throws);
    }

    /**
     * Parses a modification target: `$name` or `$name->property`.
     *
     * @param string $target Target as written in the attribute.
     * @return FrameTargetData Parsed target.
     * @throws UnsupportedException For any other form.
     */
    protected function frameTarget(string $target): FrameTargetData
    {
        return preg_match('/^\$([a-zA-Z_]\w*)(?:->([a-zA-Z_]\w*))?$/D', trim($target), $match) === 1
            ? new FrameTargetData($match[1], ($match[2] ?? '') === '' ? null : $match[2])
            : throw new UnsupportedException("Unsupported modification target {$target}: write \$name or \$name->property.");
    }

    /**
     * Lists all attributes of the function across attribute groups.
     *
     * @param Stmt\Function_|Stmt\ClassMethod|Stmt\ClassLike $function Declaration.
     * @return list<Node\Attribute> Attributes in source order.
     */
    private function attributes(Stmt\Function_|Stmt\ClassMethod|Stmt\ClassLike $function): array
    {
        return array_merge(...array_map(static fn (Node\AttributeGroup $group): array => $group->attrs, $function->attrGroups));
    }

    /**
     * Returns the contract kind of an attribute.
     *
     * @param Node\Attribute $attribute Attribute node.
     * @return ContractKindEnum|null Kind, or null for unrelated attributes.
     */
    private function kindOf(Node\Attribute $attribute): ?ContractKindEnum
    {
        return $this->attributeKinds()[strtolower($attribute->name->toString())] ?? null;
    }

    /**
     * Returns the literal expression string of a contract attribute.
     *
     * @param Node\Attribute $attribute Contract attribute.
     * @return ContractExpressionData Contract expression.
     * @throws UnsupportedException When the attribute does not have exactly one literal string argument.
     */
    private function expressionOf(Node\Attribute $attribute): ContractExpressionData
    {
        $argument = count($attribute->args) === 1 ? $attribute->args[0] : null;

        return $argument instanceof Node\Arg && $this->isLiteralArgument($argument)
            ? new ContractExpressionData($argument->value->value, LexicalScopeData::of($attribute))
            : throw new UnsupportedException('Contract requires one literal string.');
    }

    /**
     * Tells whether an argument is a plain literal string, positional or with an accepted name.
     *
     * @param Node\Arg $argument Attribute argument.
     * @return bool True for an acceptable literal string argument.
     */
    private function isLiteralArgument(Node\Arg $argument): bool
    {
        return !$argument->unpack && !$argument->byRef
            && ($argument->name === null || in_array($argument->name->toString(), $this->argumentNames(), true))
            && $argument->value instanceof Node\Scalar\String_;
    }
}
