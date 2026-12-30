<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Execution;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Compiler\Rule\PropertyFetchRule;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\PropertyModelData;
use PHPVerify\Analysis\Data\SymbolicStateData;
use PHPVerify\Analysis\Enum\ObligationEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\NullableType;
use PHPVerify\Analysis\Type\ObjectType;

/**
 * Writes properties of objects: the single authority for when a write is allowed and what the state after it is.
 *
 * The property's set visibility must admit the analysed code, whether or not the object is new. The write is safe
 * where the receiver is not null and a readonly property is still uninitialized. The object
 * must be new or declared by the function's modification targets, and a guarded property keeps its refinement,
 * so that objects of trusted classes stay well-formed at every step.
 */
final readonly class PropertyWriter
{
    /**
     * @param ExpressionCompiler $compiler Program compiler, which knows the visibility and the heap.
     * @param SymbolicSizeBudget $size Budget charged for what writes add to a state.
     */
    public function __construct(private ExpressionCompiler $compiler, private SymbolicSizeBudget $size) {}

    /**
     * Stores a value in a property.
     *
     * @param Expr\PropertyFetch $target Written property access.
     * @param ExpressionData $receiver Value of the object.
     * @param ExpressionData $value Value to store.
     * @param SymbolicStateData $state State before the write.
     * @param ProofObligationCollector $obligations Collector receiving safety, frame and refinement obligations.
     * @return array{SymbolicStateData, ExpressionData} State after the write and the stored value, of the property's type.
     * @throws UnsupportedException For computed names, inaccessible or restricted properties, or values of another type.
     */
    public function write(Expr\PropertyFetch $target, ExpressionData $receiver, ExpressionData $value, SymbolicStateData $state, ProofObligationCollector $obligations): array
    {
        if (!$target->name instanceof Node\Identifier) {
            throw new UnsupportedException('Only assignments to named properties are supported.');
        }
        $heap = $state->heap ?? throw new UnsupportedException('Unsupported property write: object state is not available.');
        $property = PropertyFetchRule::writableProperty($receiver, $target->name->toString(), $this->compiler);
        $this->assertInvariantWritable($receiver, $property, $target);
        $reference = PropertyFetchRule::reference($receiver);
        $stored = $value->assignedTo($property->type);
        $obligations->add(ObligationEnum::FrameCondition, SmtBuilder::and($state->path, $reference->safe, SmtBuilder::not($this->compiler->heaps()->allows($reference->term, $property))));
        if (!$property->externallyMutable) {
            $obligations->add(ObligationEnum::PropertyRefinement, SmtBuilder::and($state->path, SmtBuilder::not($property->refinement($stored->term))));
        }

        $writable = $property->readonly ? SmtBuilder::not($heap->isInitialized($property, $reference->term)) : SmtBuilder::true();
        $write = $stored->withSafety(SmtBuilder::and($reference->safe, $writable));
        $this->size->reserve($heap->values($property), $heap->initialization($property), $reference->term, $stored->term);
        $after = $state
            ->withPath($obligations->assumeSafe($state->path, $write))
            ->withHeap($heap->withStored($property, $reference->term, $stored->term));
        if ($property->type instanceof NullableType && $value->isPresent()) {
            $after = $after->assuming(SmtBuilder::not($property->type->nullness($after->heap?->read($property, $reference->term) ?? '')));
        }

        return [$after, $stored];
    }

    /**
     * Requires a property an invariant or transition reads to be written through `$this`, so that only a method running on an object
     * can break them: that method re-establishes the invariant before returning or calling out, and is itself held to
     * the transitions.
     *
     * @param ExpressionData $receiver Receiver of the write.
     * @param PropertyModelData $property Written property.
     * @param Expr\PropertyFetch $target Written property access.
     * @throws UnsupportedException When the property is constrained and the receiver is not `$this`.
     */
    private function assertInvariantWritable(ExpressionData $receiver, PropertyModelData $property, Expr\PropertyFetch $target): void
    {
        $class = ObjectType::of($receiver->sort)?->model();
        $self = $target->var instanceof Expr\Variable && $target->var->name === 'this';
        if ($class !== null && $class->constrains($property->name) && !$self) {
            throw new UnsupportedException("Unsupported write to {$property->slot()}: a property an invariant or transition reads can only be written through \$this.");
        }
    }
}
