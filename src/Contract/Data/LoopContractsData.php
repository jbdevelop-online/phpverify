<?php

declare(strict_types=1);

namespace PHPVerify\Contract\Data;

/**
 * Annotations of one loop.
 */
final readonly class LoopContractsData
{
    /**
     * @param list<ContractExpressionData> $invariants Invariant expressions in declaration order.
     * @param ContractExpressionData|null $variant Termination measure, or null when none is declared.
     */
    public function __construct(
        public array $invariants,
        public ?ContractExpressionData $variant,
    ) {}
}
