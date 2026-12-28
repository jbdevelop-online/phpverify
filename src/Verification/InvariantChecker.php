<?php

declare(strict_types=1);

namespace PHPVerify\Verification;

use PhpParser\Node\Expr;
use PHPVerify\Analysis\Compiler\ExpressionCompiler;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\HeapData;
use PHPVerify\Analysis\Enum\SortEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\NullableType;
use PHPVerify\Analysis\Type\ObjectType;

/**
 * Compiles class invariants and transitions of objects in a given object state.
 *
 * Invariants hold in visible states: a function assumes them of its receiver and object parameters on entry and of
 * the objects a call receives, passes and returns once it returns; it must establish them for those objects before
 * every call and at every return. Objects read from properties are never assumed to satisfy them, since a method
 * further up the call stack may be changing them.
 *
 * Transitions relate the state in which one method call on an object began to the state in which it ends. A method must
 * establish them for its receiver and never assumes them of itself.
 */
class InvariantChecker
{
    /**
     * @param ExpressionCompiler $compiler Contract compiler, whose heap services evaluate the expressions.
     */
    public function __construct(private readonly ExpressionCompiler $compiler) {}

    /**
     * Tells whether a value is an object of a class that declares invariants.
     *
     * @param ExpressionData $value Value of any type.
     * @return bool True when invariants apply to it.
     */
    public function applies(ExpressionData $value): bool
    {
        return (ObjectType::of($value->sort)?->model()->invariants ?? []) !== [];
    }

    /**
     * Tells whether a value is an object whose class invariants every method keeps: its class declares some and is
     * trusted, and it is not the object under construction.
     *
     * @param ExpressionData $value Value of any type.
     * @return bool True when code not running on the object leaves its invariants intact.
     */
    public function guarantees(ExpressionData $value): bool
    {
        $type = ObjectType::of($value->sort);

        return $type !== null && $this->applies($value) && !$this->constructs($value) && $this->compiler->heaps()->trusts($type->model());
    }

    /**
     * Tells whether a value is the object under construction, which need not satisfy its class invariants yet.
     *
     * @param ExpressionData $value Value of any type.
     * @return bool True in a constructor for the object it creates.
     */
    public function constructs(ExpressionData $value): bool
    {
        return $this->compiler->heaps()->constructing() === $value->term;
    }

    /**
     * Tells whether a value is an object of a class that declares transitions.
     *
     * @param ExpressionData $value Value of any type.
     * @return bool True when transitions apply to it.
     */
    public function restricts(ExpressionData $value): bool
    {
        return (ObjectType::of($value->sort)?->model()->transitions ?? []) !== [];
    }

    /**
     * Builds the condition that a value, if an object, satisfies its class invariants in an object state.
     *
     * @param ExpressionData $value Value of any type; null and values of other types satisfy it trivially.
     * @param HeapData $heap Object state.
     * @param string $path Path condition under which the invariants are evaluated.
     * @return string Boolean SMT term, including the invariants' well-definedness.
     */
    public function holds(ExpressionData $value, HeapData $heap, string $path = 'true'): string
    {
        $type = ObjectType::of($value->sort);
        $invariants = $type?->model()->invariants ?? [];
        if ($type === null || $invariants === []) {
            return SmtBuilder::true();
        }

        $object = $value->sort instanceof NullableType ? new ExpressionData($type, SmtBuilder::nonNull($value->term)) : new ExpressionData($type, $value->term);
        $terms = array_map(fn ($invariant): string => $this->compiler->heaps()->within($heap, function () use ($invariant, $object): string {
            $compiled = $this->compiler->compile($invariant, ['this' => $object]);

            return SmtBuilder::and($compiled->safe, $compiled->term);
        }, $path), $invariants);
        $holds = SmtBuilder::and(...$terms);

        return $value->sort instanceof NullableType ? SmtBuilder::or($value->sort->nullness($value->term), $holds) : $holds;
    }

    /**
     * Builds the conditions that a method call changed its receiver only as the transitions of its class permit.
     *
     * @param ExpressionData $receiver Receiver of the call.
     * @param HeapData $heap Object state where the call ends, whose entry state is the one where it began.
     * @param string $path Path condition under which the transitions are evaluated.
     * @return array<string, string> Boolean SMT term per transition text, including its well-definedness; empty without transitions.
     * @throws UnsupportedException When a transition is unsupported or not Boolean.
     */
    public function transitions(ExpressionData $receiver, HeapData $heap, string $path = 'true'): array
    {
        $type = ObjectType::of($receiver->sort);
        $object = $type === null ? $receiver : new ExpressionData($type, $receiver->term);

        return array_map(fn (Expr $transition): string => $this->compiler->heaps()->within($heap, function () use ($transition, $object): string {
            $compiled = $this->compiler->compileSideEffectFree($transition, ['this' => $object])->requireSort(SortEnum::Bool);

            return SmtBuilder::and($compiled->safe, $compiled->term);
        }, $path), $type?->model()->transitions ?? []);
    }

    /**
     * Builds the condition that a value satisfies its class invariants where the class is trusted, as an assumption.
     *
     * @param ExpressionData $value Value of any type.
     * @param HeapData $heap Object state.
     * @return string Boolean SMT term; true when the value's class is not trusted.
     */
    public function assumed(ExpressionData $value, HeapData $heap): string
    {
        $type = ObjectType::of($value->sort);

        return $type !== null && $this->applies($value) && $this->compiler->heaps()->trusts($type->model()) ? $this->holds($value, $heap) : SmtBuilder::true();
    }
}
