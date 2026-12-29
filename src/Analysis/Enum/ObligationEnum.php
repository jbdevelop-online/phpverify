<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Enum;

/**
 * Property every reachable return or exception must satisfy before postconditions are checked; cases are checked in declaration order.
 */
enum ObligationEnum
{
    case VariableInitialization;
    /** Every operation evaluates without a warning, error or change of type: integer ranges, offsets, keys and appends. */
    case IntegerSafety;
    case CalleePrecondition;
    /** Every changed object, directly or through a call, is new or declared by the function's modification targets. */
    case FrameCondition;
    /** Every object a call receives or passes, and every object a function returns or received, satisfies its class invariants. */
    case ClassInvariant;
    /** Every return and exception of an instance method leaves its receiver in a state its class transitions permit from the entry state. */
    case ClassTransition;
    /** Every return and exception of an implementation satisfies the contracts of the interface methods it implements. */
    case ContractCompatibility;
    case LoopInvariantInitialization;
    case LoopInvariantPreservation;
    case LoopTermination;
    /** A constructor initializes every typed property of the object it creates. */
    case PropertyInitialization;
    /** A constructor leaves every property satisfying its PHPDoc refinement, which PHP does not enforce. */
    case PropertyRefinement;
    case ReturnCoverage;
    /** Every exception leaving the function is permitted by its Throws declarations. */
    case ExceptionCoverage;
    case ContractDefinedness;

    /**
     * Returns the human-readable property name used in results.
     *
     * @return string Property description.
     */
    public function description(): string
    {
        return match ($this) {
            self::VariableInitialization => 'variable initialization',
            self::IntegerSafety => 'operation safety',
            self::CalleePrecondition => 'callee precondition',
            self::FrameCondition => 'frame condition',
            self::ClassInvariant => 'class invariant',
            self::ClassTransition => 'class transition',
            self::ContractCompatibility => 'contract compatibility',
            self::LoopInvariantInitialization => 'loop invariant initialization',
            self::LoopInvariantPreservation => 'loop invariant preservation',
            self::LoopTermination => 'termination',
            self::PropertyInitialization => 'property initialization',
            self::PropertyRefinement => 'property refinement',
            self::ReturnCoverage => 'complete return coverage',
            self::ExceptionCoverage => 'exception coverage',
            self::ContractDefinedness => 'contract well-definedness',
        };
    }

    /**
     * Tells whether the property is stated about the outcome of an execution, which PHP performs as modelled even where it fails.
     *
     * @return bool False when PHP does something else than modelled where the property fails, or the model does not follow the execution.
     */
    public function statesResult(): bool
    {
        return match ($this) {
            self::FrameCondition, self::ClassInvariant, self::ClassTransition, self::ContractCompatibility, self::PropertyInitialization, self::PropertyRefinement => true,
            self::VariableInitialization, self::IntegerSafety, self::CalleePrecondition, self::LoopInvariantInitialization, self::LoopInvariantPreservation, self::LoopTermination, self::ReturnCoverage, self::ExceptionCoverage, self::ContractDefinedness => false,
        };
    }
}
