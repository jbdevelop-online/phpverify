<?php

declare(strict_types=1);

namespace PHPVerify\Verification;

use PhpParser\Node;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PHPVerify\Analysis\Data\ExecutionResultData;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\HeapData;
use PHPVerify\Analysis\Data\PropertyModelData;
use PHPVerify\Analysis\Enum\ObligationEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\ObjectType;
use PHPVerify\Contract\Data\SignatureData;
use PHPVerify\Verification\Data\ConstructionData;

/**
 * Models the object a constructor creates, from its allocation to the state every return must leave it in.
 */
final readonly class ConstructorAnalysis
{
    /**
     * @param AnalysisHeaps $heaps Object state of the analysis.
     * @param \Closure(Node\Expr): ExpressionData $constant Compiles a constant expression, such as a property default.
     */
    public function __construct(private AnalysisHeaps $heaps, private \Closure $constant) {}

    /**
     * Allocates the object a constructor creates: properties with defaults and promoted parameters are initialized,
     * the others are not, and `$this` may only be used to access the object's properties.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $constructor Constructor declaration.
     * @param VerificationScope|null $scope Source declarations, or null.
     * @param SignatureData $signature Constructor signature.
     * @param HeapData|null $entry Heap before the allocation.
     * @return ConstructionData Object, heap at the start of the body and allocation fact.
     * @throws UnsupportedException Without a scope, for unsupported classes or when `$this` escapes.
     */
    public function begin(Stmt\Function_|Stmt\ClassMethod $constructor, ?VerificationScope $scope, SignatureData $signature, ?HeapData $entry): ConstructionData
    {
        $key = $constructor instanceof Stmt\ClassMethod ? $scope?->declarations()->classOf($constructor) : null;
        if ($scope === null || $key === null || $entry === null) {
            throw new UnsupportedException('Unsupported constructor: its class is not part of a verified source.');
        }

        $this->assertThisDoesNotEscape($constructor);
        $class = $scope->classes()->model($key);
        $type = $scope->classes()->objectType(new Node\Name\FullyQualified($class->name));
        [$reference, $heap, $allocated] = $entry->allocate($class);
        foreach ($class->properties as $property) {
            $heap = match (true) {
                $property->promoted => $heap->withStored($property, $reference, $signature->parameters[$property->name]->convertTo($property->type)->term),
                $property->default !== null => $heap->withStored($property, $reference, $this->defaultValue($property)),
                default => $heap->withInitialized($property, $reference, false),
            };
        }
        $this->heaps->construct($class, $reference);

        return new ConstructionData(new ExpressionData($type, $reference), $heap, $allocated);
    }

    /**
     * Requires `$this` to be used only to access properties, so that no other code observes the object before its constructor returns.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $constructor Constructor declaration.
     * @throws UnsupportedException When `$this` is used in any other way.
     */
    private function assertThisDoesNotEscape(Stmt\Function_|Stmt\ClassMethod $constructor): void
    {
        $finder = new NodeFinder();
        $isThis = static fn (Node $node): bool => $node instanceof Node\Expr\Variable && $node->name === 'this';
        $uses = count($finder->find($constructor->stmts ?? [], $isThis));
        $accesses = count($finder->find($constructor->stmts ?? [], static fn (Node $node): bool => $node instanceof Node\Expr\PropertyFetch && $isThis($node->var)));
        if ($uses !== $accesses) {
            throw new UnsupportedException('Unsupported constructor: $this may only be used to access its properties.');
        }
    }

    /**
     * Records the constructor's obligations at each return: every property initialized and satisfying its refinement.
     *
     * @param ExecutionResultData $execution Explored body whose obligations receive the conditions.
     * @param ConstructionData $construction Constructed object.
     */
    public function record(ExecutionResultData $execution, ConstructionData $construction): void
    {
        $type = ObjectType::of($construction->object->sort) ?? throw new \LogicException('Not an object.');
        $reference = $construction->object->term;
        foreach ($execution->returns as $return) {
            $heap = $return->heap ?? throw new \LogicException('Constructor returned without object state.');
            foreach ($type->model()->properties as $property) {
                $initialized = $heap->isInitialized($property, $reference);
                $execution->obligations->add(ObligationEnum::PropertyInitialization, SmtBuilder::and($return->path, SmtBuilder::not($initialized)));
                $refined = $property->refinement($heap->read($property, $reference));
                $execution->obligations->add(ObligationEnum::PropertyRefinement, SmtBuilder::and($return->path, $initialized, SmtBuilder::not($refined)));
            }
        }
    }

    /**
     * Compiles the default of a property, which PHP evaluates as a constant expression.
     *
     * @param PropertyModelData $property Property with a default.
     * @return string SMT term of the default, of the property's type.
     * @throws UnsupportedException When the default is not a supported, safe constant of the property's type.
     */
    private function defaultValue(PropertyModelData $property): string
    {
        $value = ($this->constant)($property->default ?? throw new \LogicException('No default.'))->convertTo($property->type);

        return $value->isSafe() ? $value->term : throw new UnsupportedException("Unsupported default of {$property->slot()}.");
    }
}
