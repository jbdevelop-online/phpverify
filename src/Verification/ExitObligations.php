<?php

declare(strict_types=1);

namespace PHPVerify\Verification;

use PHPVerify\Analysis\Data\ExecutionResultData;
use PHPVerify\Analysis\Data\ExpressionData;
use PHPVerify\Analysis\Data\ThrowPointData;
use PHPVerify\Analysis\Enum\ObligationEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Smt\SmtBuilder;
use PHPVerify\Analysis\Type\ObjectType;
use PHPVerify\Contract\Data\SignatureData;

/**
 * Records what a function must establish wherever it returns or an exception leaves it, besides its postconditions.
 */
final readonly class ExitObligations
{
    /**
     * @param InvariantChecker $checker Compiles class invariants and transitions.
     */
    public function __construct(private InvariantChecker $checker) {}

    /**
     * Records each return path on which a postcondition may be undefined.
     *
     * @param ExecutionResultData $execution Explored body whose obligations receive the conditions.
     * @param list<ExpressionData> $ensured Postcondition conjunction per return.
     */
    public function definedness(ExecutionResultData $execution, array $ensured): void
    {
        foreach ($execution->returns as $index => $return) {
            $execution->obligations->requireSafe(ObligationEnum::ContractDefinedness, $return->path, $ensured[$index]);
        }
    }

    /**
     * Records each path on which an exception no declaration permits leaves the function, or a condition may be undefined.
     *
     * @param ExecutionResultData $execution Explored body whose obligations receive the conditions.
     * @param ExceptionalContract $exceptional Permitted exceptions.
     * @param list<ExpressionData> $thrown Conditions per exception.
     */
    public function exceptions(ExecutionResultData $execution, ExceptionalContract $exceptional, array $thrown): void
    {
        foreach ($execution->throws as $index => $throw) {
            if (!$exceptional->permits($throw->exception)) {
                $execution->obligations->add(ObligationEnum::ExceptionCoverage, $throw->path);
            }
            $execution->obligations->requireSafe(ObligationEnum::ContractDefinedness, $throw->path, $thrown[$index]);
        }
    }

    /**
     * Records at each return that the receiver, the object a constructor creates and the returned object satisfy their
     * class invariants, and at each exception leaving the function that the receiver does. An object whose constructor
     * throws is never seen by other code.
     *
     * Other objects the function received satisfied them on entry, and only a method running on an object writes the
     * properties its invariants read, so they keep them; calls preserve them by their own obligations.
     *
     * @param ExecutionResultData $execution Explored body whose obligations receive the conditions.
     * @param SignatureData $signature Signature, including `this` for instance methods.
     * @param ExpressionData|null $object Object a constructor creates.
     */
    public function invariants(ExecutionResultData $execution, SignatureData $signature, ?ExpressionData $object): void
    {
        $received = array_values(array_filter([$signature->parameters['this'] ?? null, $object], fn (?ExpressionData $value): bool => $value !== null && $this->checker->applies($value)));
        foreach ($execution->returns as $return) {
            $values = $this->checker->applies($return->value) ? [...$received, $return->value] : $received;
            if ($values === [] || $return->heap === null) {
                continue;
            }
            $holds = SmtBuilder::and(...array_map(fn (ExpressionData $value): string => $this->checker->holds($value, $return->heap, $return->path), $values));
            $execution->obligations->add(ObligationEnum::ClassInvariant, SmtBuilder::and($return->path, SmtBuilder::not($holds)));
        }

        $receiver = $signature->parameters['this'] ?? null;
        foreach ($receiver === null ? [] : $execution->throws as $throw) {
            $holds = $throw->heap === null ? SmtBuilder::true() : $this->checker->holds($receiver, $throw->heap, $throw->path);
            $execution->obligations->add(ObligationEnum::ClassInvariant, SmtBuilder::and($throw->path, SmtBuilder::not($holds)));
        }
    }

    /**
     * Records at each return and at each exception leaving an instance method that its receiver changed from the entry
     * state only as the transitions of its class permit. The method never assumes them of itself.
     *
     * No other object needs a condition: only a method running on an object writes the properties its transitions read,
     * and that method records its own. A constructor has no receiver, since its object has no previous state.
     *
     * @param ExecutionResultData $execution Explored body whose obligations receive the conditions.
     * @param SignatureData $signature Signature, including `this` for instance methods.
     * @throws UnsupportedException When a transition is unsupported or object state is not available.
     */
    public function transitions(ExecutionResultData $execution, SignatureData $signature): void
    {
        $receiver = $signature->parameters['this'] ?? null;
        if ($receiver === null || (ObjectType::of($receiver->sort)?->model()->transitions ?? []) === []) {
            return;
        }

        foreach ([...$execution->returns, ...$execution->throws] as $exit) {
            $heap = $exit->heap ?? throw new UnsupportedException('Unsupported transition: object state is not available.');
            foreach ($this->checker->transitions($receiver, $heap, $exit->path) as $expression => $permitted) {
                $where = $exit instanceof ThrowPointData ? 'where an exception leaves' : 'at a return';
                $execution->obligations->add(ObligationEnum::ClassTransition, SmtBuilder::and($exit->path, SmtBuilder::not($permitted)), "{$expression} {$where}");
            }
        }
    }
}
